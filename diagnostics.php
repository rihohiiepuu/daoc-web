<?php
declare(strict_types=1);

// The server writes UTC DateTime.ToString("O") with seven fractional digits.
function botTimestamp(?string $value): ?int {
    if (!preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.\d{1,7})?Z$/D', $value ?? '', $match)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $match[1], new DateTimeZone('UTC'));
    return $date && $date->format('Y-m-d\TH:i:s') === $match[1] ? $date->getTimestamp() : null;
}

function diagnostics(SQLite3 $db, int $now): void {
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
