<?php
declare(strict_types=1);

// The server writes UTC DateTime.ToString("O") with seven fractional digits.
function botTimestamp(?string $value): ?int {
    if (!preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.\d{1,7})?Z$/D', $value ?? '', $match)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $match[1], new DateTimeZone('UTC'));
    return $date && $date->format('Y-m-d\TH:i:s') === $match[1] ? $date->getTimestamp() : null;
}

function diagnostics(SQLite3 $db, int $now): void {
    if (isset($_GET['hours'])) {
        echo '<a href="?page=diagnostics">← Saved diagnostics</a>';
        progressionHistory($db, $now);
        return;
    }
    echo '<a href="?page=diagnostics&amp;hours=24">View progression history →</a>';
    $minutes = filter_var($_GET['minutes'] ?? null, FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1, 'max_range'=>10080, 'default'=>45]]);
    $onlyGaps = ($_GET['gaps'] ?? '') === '1';
    $list = $levels = $zones = $activities = [];
    $total = $gaps = $unknown = $dead = 0;
    foreach (rows($db, 'SELECT BotId, Name, Realm, ClassName, Level, IsOnline, IsAlive, IsRetired,
        ZoneName, Activity, CurrentGoal, LastSavedUtc, LastMeaningfulProgressUtc, DeathCount, RecoveryCount
        FROM offline_world_bots ORDER BY Name, BotId') as $bot) {
        $status = botStatus($bot);
        if ($status === 'Retired') continue;
        $total++;
        $realm = REALMS[$bot['Realm']] ?? $bot['Realm'];
        $class = $bot['ClassName'];
        $level = (int)$bot['Level'];
        $band = $level >= 1 && $level <= 50 ? intdiv($level - 1, 10) : 5;
        $levels[$realm][$class] ??= array_fill(0, 6, 0);
        $levels[$realm][$class][$band]++;
        $zone = $bot['ZoneName'];
        $activity = $bot['Activity'];
        $zones[$zone] = ($zones[$zone] ?? 0) + 1;
        $activities[$activity] = ($activities[$activity] ?? 0) + 1;

        $saved = botTimestamp($bot['LastSavedUtc']);
        $progress = botTimestamp($bot['LastMeaningfulProgressUtc']);
        $age = $saved === null ? 'Unknown' : ($saved > $now ? 'Future' : intdiv($now - $saved, 60));
        $gap = null;
        if ($status === 'Dead') $dead++;
        if ($status === 'Online') {
            if (!is_int($age) || $progress === null || $progress > $saved) {
                $unknown++;
            } else {
                $gap = intdiv($saved - $progress, 60);
            }
        }
        $review = $gap !== null && $gap >= $minutes;
        if ($review) $gaps++;
        if ($onlyGaps && !$review) continue;
        $list[] = [$bot['BotId'], $bot['Name'], $gap ?? ($status === 'Online' ? 'Unknown' : null),
            $age, $status, $bot['DeathCount'], $bot['RecoveryCount'], $level, $realm, $class,
            $zone, $activity, $bot['CurrentGoal'], $bot['LastMeaningfulProgressUtc'], $bot['LastSavedUtc']];
    }
    // Keep unavailable gaps below measured ones, preserving name order on ties.
    usort($list, static fn($a, $b) => (is_int($b[2]) ? $b[2] : -1) <=> (is_int($a[2]) ? $a[2] : -1));

    echo '<p>Persistent bots excluding retired records. Times calculated at '.gmdate('Y-m-d H:i:s', $now).' UTC.</p>';
    facts(['Saved bots'=>$total, "Gaps ≥ $minutes min"=>$gaps, 'Unknown gaps (online)'=>$unknown, 'Marked dead'=>$dead]);
    if (!$total) {
        echo '<p>No non-retired bots saved.</p>';
        return;
    }
    echo '<details><summary>Levels by realm and class</summary>';
    $distribution = [];
    ksort($levels);
    foreach ($levels as $realm=>$classes) {
        ksort($classes);
        foreach ($classes as $class=>$counts) $distribution[] = [$realm, $class, array_sum($counts), ...$counts];
    }
    table(['Realm','Class','Total','1–10','11–20','21–30','31–40','41–50','Other'], $distribution);
    echo '</details>';
    foreach (['Zone'=>$zones, 'Activity'=>$activities] as $label=>$counts) {
        arsort($counts);
        echo '<details><summary>'.$label.' counts</summary>';
        table([$label,'Bots'], array_map(null, array_keys($counts), array_values($counts)));
        echo '</details>';
    }
    echo '<h2>Progress at last save</h2>
        <p>Gap measures minutes from the last recorded progress to the save for bots marked online and alive.
        Movement, rewards and recovery can all count as progress. A long gap alone cannot confirm a stall.
        Check save age before comparing with <a href="?page=live">Live</a>.</p>
        <form class="diagnostics" method="get">
        <input type="hidden" name="page" value="diagnostics">
        <label>Minimum gap (min) <input name="minutes" type="number" min="1" max="10080" required value="'.$minutes.'"></label>
        <label><input type="checkbox" name="gaps" value="1"'.($onlyGaps ? ' checked' : '').'> Only show gaps at or above minimum</label>
        <button>Apply</button></form>';
    if (!$list) {
        echo '<p>No measured gaps meet this minimum.</p>';
        return;
    }
    table(['Name','Gap (min)','Save age (min)','Status','Deaths','Recoveries','Level','Realm','Class',
        'Zone','Activity','Goal','Last progress (UTC)','Last save (UTC)'], $list, true, true);
}

function historyWindow(string $path, int $hours, ?int $id = null): array {
    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(1500);
    try {
        $db->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON; BEGIN');
        if ($db->querySingle('PRAGMA application_id') !== 0x44414F43) throw new UnexpectedValueException();
        $status = $db->querySingle('SELECT count(*) AS total, max(at) AS latest FROM samples', true);
        $end = $status['latest'];
        if ($end === null) return [null, null, [], $status];
        $status['bots'] = $db->querySingle('SELECT count(*) FROM stats WHERE at=(SELECT max(at) FROM samples)');
        $status['previous'] = $db->querySingle('SELECT at FROM samples ORDER BY at DESC LIMIT 1 OFFSET 1');
        $first = $db->prepare('SELECT min(at) FROM samples WHERE at >= :since');
        $first->bindValue(':since', $end - $hours * 3600, SQLITE3_INTEGER);
        $start = $first->execute()->fetchArray(SQLITE3_NUM)[0];
        $changes = [];
        if ($id !== null) {
            // Drive the lookup by sample so each point uses the (at, bot) primary key.
            $stmt = $db->prepare('SELECT s.at, b.level, b.xp, b.rp, b.deaths, b.recoveries, b.saved
                FROM samples s CROSS JOIN stats b ON b.at=s.at AND b.bot=:id
                WHERE s.at BETWEEN :start AND :end ORDER BY s.at');
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->bindValue(':start', $start, SQLITE3_INTEGER);
            $stmt->bindValue(':end', $end, SQLITE3_INTEGER);
            $result = $stmt->execute();
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) $changes[] = $row;
        } elseif ($start !== $end) {
            $stmt = $db->prepare('SELECT b.bot, b.level-a.level, b.xp-a.xp, b.rp-a.rp,
                b.deaths-a.deaths, b.recoveries-a.recoveries, a.saved, b.saved
                FROM stats a JOIN stats b ON a.bot=b.bot WHERE a.at=:start AND b.at=:end');
            $stmt->bindValue(':start', $start, SQLITE3_INTEGER);
            $stmt->bindValue(':end', $end, SQLITE3_INTEGER);
            $result = $stmt->execute();
            while ($row = $result->fetchArray(SQLITE3_NUM)) {
                $id = array_shift($row);
                $changes[$id] = $row;
            }
        }
        return [$start, $end, $changes, $status];
    } finally {
        $db->close();
    }
}

function progressionHistory(SQLite3 $game, int $now): void {
    $options = [1=>'1 hour', 6=>'6 hours', 24=>'24 hours', 168=>'7 days'];
    $hours = filter_var($_GET['hours'], FILTER_VALIDATE_INT);
    if (!isset($options[$hours])) $hours = 24;
    $id = null;
    $suffix = '';
    if (isset($_GET['id'])) {
        $id = filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $stmt = $game->prepare('SELECT Name FROM offline_world_bots WHERE BotId=:id');
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $bot = $id ? $stmt->execute()->fetchArray(SQLITE3_ASSOC) : null;
        if (!$bot) {
            http_response_code(404);
            echo '<p>Bot not found.</p>';
            return;
        }
        $suffix = '&amp;id='.$id;
        echo '<h2>'.h($bot['Name']).' · Progression timeline</h2>
            <a href="?page=bots'.$suffix.'">Bot details</a> ·
            <a href="?page=diagnostics&amp;hours='.$hours.'">Compare all bots</a>';
    } else {
        echo '<h2>Progression history</h2>';
    }
    echo '<p class="windows">';
    foreach ($options as $key=>$label) {
        echo $hours === $key ? '<strong>'.$label.'</strong>' :
            '<a href="?page=diagnostics&amp;hours='.$key.$suffix.'">'.$label.'</a>';
    }
    echo '</p>';
    $path = getenv('DAOC_HISTORY') ?: '/var/lib/daoc-history/bots.sqlite3';
    if (!is_file($path)) {
        echo '<p>No history file found. Enable the optional five-minute history collector to start sampling.</p>';
        return;
    }
    if (!is_readable($path)) {
        echo '<p class="warning">History unavailable. The web server cannot read the history file. Check file permissions and the PHP-FPM group.</p>';
        return;
    }
    if (filesize($path) === 0) {
        echo '<p class="warning">History unavailable. The history file is empty. Check the daoc-history.service journal for failed collections.</p>';
        return;
    }
    try {
        [$start, $end, $changes, $status] = historyWindow($path, $hours, $id);
    } catch (UnexpectedValueException $e) {
        echo '<p class="warning">History unavailable. The database lacks the WebUI history identifier. Check DAOC_HISTORY and the collector output path.</p>';
        return;
    } catch (Throwable $e) {
        echo '<p class="warning">History unavailable. SQLite could not read the history database. Check the collector journal and installed schema.</p>';
        return;
    }
    if ($end === null) {
        echo '<p class="warning">No snapshots recorded. Check the daoc-history.service journal.</p>';
        return;
    }
    $age = $now - $end;
    $interval = $status['previous'] === null ? null : $end - $status['previous'];
    echo '<h2>History collection</h2>';
    facts(['Latest snapshot (UTC)'=>gmdate('Y-m-d H:i:s', $end),
        'Bots in latest snapshot'=>$status['bots'], 'Snapshots retained'=>$status['total'],
        'Last interval'=>$interval === null ? 'First snapshot' : round($interval / 60, 1).' min']);
    if ($age < -5) {
        echo '<p class="warning">Latest snapshot is ahead of the dashboard clock.</p>';
    } elseif ($age > 900) {
        echo '<p class="warning">History is stale. Last snapshot was '.intdiv($age, 60).' minutes ago. Check daoc-history.timer and daoc-history.service.</p>';
    } else {
        echo '<p>Latest snapshot '.($age < 60 ? 'less than a minute' : intdiv($age, 60).' min').' ago. Expected interval is five minutes.</p>';
    }
    if ($interval > 600) echo '<p class="warning">More than ten minutes elapsed between the last two snapshots.</p>';
    if (!$status['bots']) echo '<p class="warning">The latest snapshot contains no non-retired bots.</p>';
    echo '<h2>'.($id === null ? 'Roster changes' : 'Bot changes').'</h2>';
    if ($id !== null) {
        botTimeline($changes, $hours, $end);
        return;
    }
    echo '<p>Sampled '.gmdate('Y-m-d H:i:s', $start).' to '.gmdate('Y-m-d H:i:s', $end).' UTC.</p>';
    if ($end === $start) {
        echo '<p>Two samples within this window are needed. Try a longer window or wait for the next collection.</p>';
        return;
    }
    if ($end - $start < $hours * 3600 - 360) echo '<p class="warning">Only part of this window is available.</p>';
    $list = [];
    $xp = $rp = $levelled = $total = 0;
    foreach (rows($game, 'SELECT BotId, Name, Realm, ClassName, IsRetired FROM offline_world_bots ORDER BY Name') as $bot) {
        if (filter_var($bot['IsRetired'], FILTER_VALIDATE_BOOLEAN)) continue;
        $total++;
        $delta = $changes[$bot['BotId']] ?? null;
        if (!$delta) continue;
        [$level, $experience, $points, $deaths, $recoveries, $before, $after] = $delta;
        if ($experience > 0) $xp++;
        if ($points > 0) $rp++;
        if ($level > 0) $levelled++;
        $list[] = [$bot['BotId'], $bot['Name'], $level, number_format($experience), number_format($points),
            $deaths, $recoveries, REALMS[$bot['Realm']] ?? $bot['Realm'], $bot['ClassName'], $before, $after];
    }
    facts(['Bots compared'=>count($list).' / '.$total, 'Gained XP'=>$xp, 'Gained realm points'=>$rp, 'Levelled up'=>$levelled]);
    echo '<p>Net changes for current non-retired bots present in both samples. Names, realms and classes come from the current roster.
        Zero change can mean the same save was sampled twice. Check the save times before inferring inactivity.</p>';
    if (!$list) {
        echo '<p>No current bots matched both samples.</p>';
        return;
    }
    echo '<section class="progression">';
    table(['Name','Δ Level','Δ XP','Δ RP','Δ Deaths','Δ Recoveries','Realm','Class','First save (UTC)','Last save (UTC)'], $list, true, true);
    echo '</section>';
}

function botTimeline(array $samples, int $hours, ?int $end): void {
    if (!$samples) {
        echo '<p>No samples for this bot in this window. Try a longer window or check the history collector.</p>';
        return;
    }
    $first = $samples[0];
    $last = $samples[count($samples)-1];
    echo '<p>'.count($samples).' samples from '.gmdate('Y-m-d H:i:s', $first['at']).' to '.
        gmdate('Y-m-d H:i:s', $last['at']).' UTC.</p>';
    if ($last['at'] !== $end) echo '<p class="warning">This bot is missing from the latest collection.</p>';
    if (count($samples) === 1) {
        echo '<p>Only one sample available. Changes need a second sample.</p>';
    } else {
        if ($last['at'] - $first['at'] < $hours * 3600 - 360) echo '<p class="warning">Only part of this window is available.</p>';
        facts(['Level'=>$first['level'].' → '.$last['level'], 'Net XP'=>number_format($last['xp']-$first['xp']),
            'Net realm points'=>number_format($last['rp']-$first['rp']), 'Δ Deaths'=>$last['deaths']-$first['deaths'],
            'Δ Recoveries'=>$last['recoveries']-$first['recoveries']]);
        experienceChart($samples);
    }

    $rows = [];
    $previous = null;
    foreach ($samples as $point) {
        $interval = $previous ? $point['at'] - $previous['at'] : null;
        $row = [gmdate('Y-m-d H:i:s', $point['at']), $interval === null ? 'Baseline' :
            ($interval > 600 ? 'Gap · ' : '').round($interval/60, 1).' min', $point['level']];
        foreach (['xp','rp','deaths','recoveries'] as $key) {
            $row[] = $previous ? number_format($point[$key] - $previous[$key]) : null;
        }
        $rows[] = [...$row, number_format($point['xp']), number_format($point['rp']),
            $point['deaths'], $point['recoveries'], $point['saved']];
        $previous = $point;
    }
    echo '<p>Newest first. Changes compare each sample with the previous one. Intervals over 10 minutes are marked as gaps.
        Collection times show when the saved counters were read. Repeated saves can hide activity.</p>';
    echo '<section class="progression">';
    table(['Sample (UTC)','Interval','Level','Δ XP','Δ RP','Δ Deaths','Δ Recoveries','XP','RP','Deaths','Recoveries','Save (UTC)'], array_reverse($rows));
    echo '</section>';
}

function experienceChart(array $samples): void {
    $xp = array_column($samples, 'xp');
    $low = min($xp);
    $high = max($xp);
    $start = $samples[0]['at'];
    $duration = $samples[count($samples)-1]['at'] - $start;
    $path = '';
    $markers = '';
    $previous = null;
    foreach ($samples as $point) {
        $x = round(5 + 990 * ($point['at'] - $start) / $duration, 2);
        $y = $low === $high ? 75 : round(145 - 140 * ($point['xp'] - $low) / ($high - $low), 2);
        $gap = $previous === null || $point['at'] - $previous > 600;
        $path .= ($gap ? 'M' : 'L').$x.' '.$y;
        if ($gap || count($samples) <= 80) {
            $markers .= '<circle cx="'.$x.'" cy="'.$y.'" r="3"/>';
        }
        $previous = $point['at'];
    }
    echo '<figure class="xp-chart"><figcaption>Saved XP · '.number_format($low).' to '.number_format($high).'</figcaption>
        <svg viewBox="0 0 1000 150" role="img" aria-label="Saved experience over time, oldest to newest">
        <path d="'.$path.'" stroke="currentColor" stroke-width="2" fill="none"/>
        <g fill="currentColor">'.$markers.'</g></svg>
        <div><span>'.gmdate('M j H:i', $start).'</span><span>UTC</span><span>'.gmdate('M j H:i', $previous).'</span></div></figure>';
}
