<?php
declare(strict_types=1);

function liveState(): void {
    $path = getenv('DAOC_LIVE') ?: '/run/daoc-webui/state.json';
    $raw = @file_get_contents($path);
    $snapshot = $raw ? json_decode($raw, true) : null;
    if (!isset($snapshot['at'])) {
        echo '<p class="warning">Live feed unavailable. Check the daoc-webui timer and snapshot permissions.</p>';
        return;
    }
    $age = time() - $snapshot['at'];
    $when = gmdate('Y-m-d H:i:s', $snapshot['at']).' UTC';
    if ($age < -5 || $age > 30) {
        echo '<p class="warning">Updates stopped. Last poll · '.$when.'</p>';
        return;
    }
    $s = $snapshot['status'];
    if (!$s) {
        echo '<p class="warning">Collector running. Game server unreachable or status unavailable · '.$when.'</p>';
        return;
    }
    $seconds = (int)$s['uptimeSeconds'];
    echo '<p class="healthy">'.h($s['name']).' · Server responding · '.$when.'</p>';
    facts(['Players online'=>$s['playersOnline'], 'Active bots'=>$s['botsOnline'].' / '.$s['botRoster'],
        'Uptime'=>sprintf('%dd %02dh %02dm', intdiv($seconds,86400), intdiv($seconds,3600)%24, intdiv($seconds,60)%60),
        'Population'=>$s['populationEnabled'] ? 'Enabled' : 'Disabled',
        'Active bot limit'=>$s['maxActiveBots'] ?: 'Whole roster', 'Server edition'=>$s['edition']]);
    $bots = $snapshot['bots'];
    if (is_array($bots)) {
        $counts = [];
        $active = [];
        foreach ($bots as $bot) {
            $realm = $bot['realm'];
            $counts[$realm] ??= [$realm,0,0,0,0];
            $counts[$realm][1]++;
            $counts[$realm][$bot['level'] < 20 ? 2 : ($bot['level'] < 50 ? 3 : 4)]++;
            $active[] = [$bot['id'],$bot['name'],$realm,$bot['class'],$bot['level'],$bot['zone'],$bot['activity'],$bot['goal']];
        }
        echo '<h2>Active bots by realm</h2>';
        table(['Realm','Total','Level 1–19','Level 20–49','Level 50'], $counts);
        echo '<h2>Active bots</h2><p>Select a name for saved gear and progression. Activity and goals use the latest bot record.</p>';
        table(['Name','Realm','Class','Level','Zone','Activity','Goal'], $active, true, true);
    } else echo '<p class="warning">Active bot list unavailable.</p>';

    $rvr = $snapshot['rvr'];
    echo '<h2>Realm warfare</h2>';
    $updated = strtotime($rvr['updatedUtc'] ?? '');
    if (!$updated || abs(time()-$updated) > 90) {
        echo '<p>Waiting for a recent RvR report.</p>';
        return;
    }
    echo '<p>Report · '.gmdate('Y-m-d H:i:s', $updated).' UTC · Updated roughly every 30 seconds</p>';
    $objectives = [];
    foreach ($rvr['objectives'] as $o) {
        $objectives[] = [$o['kind'],$o['name'],$o['owner'],$o['state'],$o['location'],$o['forces']];
    }
    table(['Type','Objective','Owner','State','Location','Forces'], $objectives, true);
    echo '<h2>Battlegrounds</h2><p>Bot counts show inside / travelling.</p>';
    $grounds = [];
    foreach ($rvr['battlegrounds'] as $bg) {
        $row = [$bg['name'], $bg['minLevel'].'–'.$bg['maxLevel'], $bg['centralKeep'], $bg['owner']];
        foreach (['albion','midgard','hibernia'] as $realm) {
            $row[] = $bg[$realm.'Inside'].' / '.$bg[$realm.'Travelling'];
        }
        $grounds[] = $row;
    }
    table(['Name','Levels','Central keep','Owner','Albion','Midgard','Hibernia'], $grounds);
}
