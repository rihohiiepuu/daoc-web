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

function historyWindow(string $path, int $hours): array {
    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(1500);
    try {
        $db->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON; BEGIN');
        if ($db->querySingle('PRAGMA application_id') !== 0x44414F43) throw new RuntimeException();
        $end = $db->querySingle('SELECT max(at) FROM samples');
        if ($end === null) return [null, null, []];
        $first = $db->prepare('SELECT min(at) FROM samples WHERE at >= :since');
        $first->bindValue(':since', $end - $hours * 3600, SQLITE3_INTEGER);
        $start = $first->execute()->fetchArray(SQLITE3_NUM)[0];
        $changes = [];
        if ($start !== $end) {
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
        return [$start, $end, $changes];
    } finally {
        $db->close();
    }
}

function progressionHistory(SQLite3 $game, int $now): void {
    $options = [1=>'1 hour', 6=>'6 hours', 24=>'24 hours', 168=>'7 days'];
    $hours = filter_var($_GET['hours'], FILTER_VALIDATE_INT);
    if (!isset($options[$hours])) $hours = 24;
    echo '<h2>Progression history</h2><p class="windows">';
    foreach ($options as $key=>$label) {
        echo $hours === $key ? '<strong>'.$label.'</strong>' :
            '<a href="?page=diagnostics&amp;hours='.$key.'">'.$label.'</a>';
    }
    echo '</p>';
    $path = getenv('DAOC_HISTORY') ?: '/var/lib/daoc-history/bots.sqlite3';
    if (!is_file($path)) {
        echo '<p>No history file found. Enable the optional five-minute history collector to start sampling.</p>';
        return;
    }
    try {
        [$start, $end, $changes] = historyWindow($path, $hours);
    } catch (Throwable $e) {
        echo '<p class="warning">History unavailable. Check the history file, permissions and collector service.</p>';
        return;
    }
    if ($end !== null && ($now - $end > 900 || $end > $now + 5)) {
        echo '<p class="warning">Latest sample is stale or ahead of the dashboard clock.</p>';
    }
    if ($end !== null) echo '<p>Sampled '.gmdate('Y-m-d H:i:s', $start).' to '.gmdate('Y-m-d H:i:s', $end).' UTC.</p>';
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
