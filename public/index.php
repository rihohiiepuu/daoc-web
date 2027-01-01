<?php
declare(strict_types=1);
require dirname(__DIR__).'/game.php';
ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

function h(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rows(SQLite3 $db, string $sql): Generator {
    $result = $db->query($sql);
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) yield $row;
}

function table(array $headers, iterable $data, bool $search = false, bool $links = false): void {
    if ($search) {
        echo '<div class="tools"><input type="search" aria-label="Filter rows" placeholder="Search any column…"><output></output></div>';
    }
    echo '<div class="scroll"><table><thead><tr>';
    foreach ($headers as $label) echo '<th scope="col">'.h($label).'</th>';
    echo '</tr></thead><tbody>';
    $count = 0;
    foreach ($data as $row) {
        $count++;
        echo '<tr>';
        if ($links) {
            $id = (int)array_shift($row);
            echo '<td><a href="?page=bots&amp;id='.$id.'">'.h(array_shift($row)).'</a></td>';
        }
        foreach ($row as $value) echo '<td>'.h($value === '' || $value === null ? '—' : $value).'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
    if (!$count) echo '<p>No saved records.</p>';
}

function facts(array $data): void {
    echo '<dl>';
    foreach ($data as $label=>$value) {
        echo '<div><dt>'.h($label).'</dt><dd>'.h($value === '' || $value === null ? '—' : $value).'</dd></div>';
    }
    echo '</dl>';
}

function overview(SQLite3 $db): void {
    $totals = array_fill(0, 4, [0,0,0,0,0]);
    foreach (rows($db, 'SELECT Realm, count(*) AS N FROM DOLCharacters GROUP BY Realm') as $r) {
        $totals[$r['Realm']][0] = $r['N'];
    }
    $latest = '';
    foreach (rows($db, 'SELECT Realm, IsOnline, IsAlive, IsRetired, Level, LastUpdateUtc FROM offline_world_bots') as $b) {
        $realm = $b['Realm'];
        $status = botStatus($b);
        $totals[$realm][1]++;
        if (in_array($status, ['Online','Dead'], true)) $totals[$realm][2]++;
        if ($b['Level'] == 50) $totals[$realm][3]++;
        if ($status === 'Retired') $totals[$realm][4]++;
        $latest = max($latest, $b['LastUpdateUtc']);
    }
    facts(['Player characters'=>array_sum(array_column($totals,0)), 'Saved bots'=>array_sum(array_column($totals,1)),
        'Bots marked online'=>array_sum(array_column($totals,2)), 'Level 50 bots'=>array_sum(array_column($totals,3))]);
    echo '<h2>Population by realm</h2>';
    $list = [];
    foreach ($totals as $id=>$counts) {
        if ($id || array_sum($counts)) $list[] = [REALMS[$id] ?? $id, ...$counts];
    }
    table(['Realm','Players','Bots','Online bots','Level 50 bots','Retired bots'], $list);
    echo '<p>Latest bot update (UTC) · '.h($latest ?: 'Unavailable').'</p><h2>Last server sample</h2>';
    $stats = $db->querySingle('SELECT StatDate, Clients, CPU, Memory, AlbionPlayers, MidgardPlayers, HiberniaPlayers FROM serverstats ORDER BY StatDate DESC LIMIT 1', true);
    if ($stats) {
        facts(['Recorded'=>$stats['StatDate'], 'Clients'=>$stats['Clients'], 'CPU'=>round($stats['CPU'],1).'%',
            'Managed memory'=>round($stats['Memory']/1024).' MiB', 'Albion'=>$stats['AlbionPlayers'],
            'Midgard'=>$stats['MidgardPlayers'], 'Hibernia'=>$stats['HiberniaPlayers']]);
    } else echo '<p>No server statistics recorded.</p>';
    echo '<h2>Bot objectives</h2>';
    table(['Assignment','Bots'], rows($db, 'SELECT ObjectiveKind, count(*) FROM offline_world_bots GROUP BY ObjectiveKind ORDER BY count(*) DESC'));
}

function roster(SQLite3 $db, bool $bots): Generator {
    $sql = $bots ? 'SELECT BotId, Name, Realm, ClassName, Level, RealmPoints, IsOnline, IsAlive, IsRetired, ZoneName, Activity FROM offline_world_bots'
                 : 'SELECT Name, Realm, Class, Level, RealmLevel, RealmPoints, Region, LastPlayed FROM DOLCharacters';
    foreach (rows($db, $sql.' ORDER BY Name COLLATE NOCASE') as $c) {
        $row = [$c['Name'], REALMS[$c['Realm']] ?? $c['Realm'],
            $bots ? $c['ClassName'] : (CLASSES[$c['Class']] ?? $c['Class']), $c['Level'],
            rankLabel((int)$c['RealmPoints'], $bots ? null : (int)$c['RealmLevel']), number_format((int)$c['RealmPoints'])];
        yield $bots ? [$c['BotId'], ...$row, botStatus($c), $c['ZoneName'], $c['Activity']]
                    : [...$row, $c['Region'], $c['LastPlayed']];
    }
}

function detail(SQLite3 $db): void {
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $stmt = $db->prepare('SELECT Name, Realm, ClassName, Level, RealmPoints, Experience,
        MoneyCopper, DeathCount, IsRetired, IsOnline, IsAlive, ZoneName, Activity, CurrentGoal, LastUpdateUtc
        FROM offline_world_bots WHERE BotId = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $b = $id ? $stmt->execute()->fetchArray(SQLITE3_ASSOC) : null;
    echo '<a href="?page=bots">← All bots</a>';
    if (!$b) {
        http_response_code(404);
        echo '<p>Bot not found.</p>';
        return;
    }
    echo '<h2>'.h($b['Name']).'</h2>';
    echo '<a href="?page=diagnostics&amp;hours=24&amp;id='.$id.'">View progression timeline →</a>';
    facts(['Realm'=>REALMS[$b['Realm']] ?? $b['Realm'], 'Class'=>$b['ClassName'], 'Level'=>$b['Level'],
        'Realm rank'=>rankLabel((int)$b['RealmPoints']), 'Realm points'=>number_format((int)$b['RealmPoints']),
        'Experience'=>number_format((int)$b['Experience']), 'Copper'=>number_format((int)$b['MoneyCopper']),
        'Deaths'=>$b['DeathCount'], 'Status'=>botStatus($b), 'Zone'=>$b['ZoneName'], 'Activity'=>$b['Activity'],
        'Goal'=>$b['CurrentGoal'], 'Last update (UTC)'=>$b['LastUpdateUtc']]);
    foreach (inventory($db, $id) as $name=>$items) {
        if (!$items && $name === 'Other storage') continue;
        echo '<h2>'.$name.' · '.count($items).'</h2>';
        table(['Slot','Item','Qty','Level','Quality','Condition'], $items);
    }
}

function serverConfig(): void {
    $file = getenv('DAOC_CONFIG');
    if (!$file) return;
    $xml = function_exists('simplexml_load_file') && is_readable($file)
        ? simplexml_load_file($file, SimpleXMLElement::class, LIBXML_NONET)
        : false;
    if (!$xml || !isset($xml->Server)) {
        echo '<p>Optional configuration unavailable. Check DAOC_CONFIG and PHP SimpleXML.</p>';
        return;
    }
    // Never render the DB connection string, IP addresses or arbitrary XML keys.
    $settings = [];
    foreach (['ServerName', 'GameType', 'AutoAccountCreation', 'Port', 'UdpPort',
              'DBType', 'DBAutosave', 'DBAutosaveInterval', 'MetricsEnabled'] as $name) {
        if (isset($xml->Server->$name)) $settings[$name] = (string)$xml->Server->$name;
    }
    facts($settings);
}

function rules(SQLite3 $db): Generator {
    foreach (rows($db, 'SELECT Category, "Key", Value, DefaultValue, Description FROM ServerProperty ORDER BY Category, "Key"') as $r) {
        if (preg_match('/password|passwd|secret|webhook(?!_active)|serverlistupdate_user|email|api_key|access_key|private_key|token(?!s$)|url|connectionstring|credential/i', $r['Key'])) {
            $r['Value'] = $r['DefaultValue'] = 'Hidden';
        }
        yield $r;
    }
}

function world(SQLite3 $db): void {
    echo '<h2>Relics</h2>';
    $relics = [];
    foreach (rows($db, 'SELECT RelicID, OriginalRealm, Realm, Region, LastCaptureDate FROM Relic ORDER BY RelicID') as $r) {
        $relics[] = [$r['RelicID'], REALMS[$r['OriginalRealm']] ?? '—', REALMS[$r['Realm']] ?? '—', $r['Region'], $r['LastCaptureDate']];
    }
    table(['ID','Origin','Owner','Region','Last capture'], $relics);
    echo '<h2>Keeps and towers</h2>';
    $keeps = [];
    foreach (rows($db, 'SELECT Name, KeepID, Region, OriginalRealm, Realm, Level, ClaimedGuildName FROM "Keep" ORDER BY Region, Name') as $k) {
        $keeps[] = [$k['Name'] ?: $k['KeepID'], $k['Region'], REALMS[$k['OriginalRealm']] ?? '—',
            REALMS[$k['Realm']] ?? '—', $k['Level'], $k['ClaimedGuildName']];
    }
    table(['Name','Region','Origin','Owner','Level','Guild'], $keeps, true);
}

$pages = ['live'=>'Live', 'overview'=>'Saved overview', 'rules'=>'Server rules', 'world'=>'World state', 'players'=>'Players', 'bots'=>'Bots', 'diagnostics'=>'Bot diagnostics'];
$page = $_GET['page'] ?? '';
if (!is_string($page) || !isset($pages[$page])) $page = is_file(getenv('DAOC_LIVE') ?: '/run/daoc-webui/state.json') ? 'live' : 'overview';
$title = $pages[$page];
ob_start();
if ($page === 'live') {
    require dirname(__DIR__).'/live.php';
    liveState();
} else try {
    $path = getenv('DAOC_DB');
    if (!$path || !is_readable($path) || !is_file($path)) throw new RuntimeException();
    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(1500);
    $db->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON; BEGIN');
    switch ($page) {
        case 'overview': overview($db); break;
        case 'diagnostics':
            require dirname(__DIR__).'/diagnostics.php';
            diagnostics($db, time());
            break;
        case 'world': world($db); break;
        case 'rules':
            serverConfig();
            echo '<p>Saved server properties and defaults. Sensitive values are hidden.</p>';
            table(['Category','Property','Value','Default','Description'], rules($db), true);
            break;
        case 'players':
        case 'bots':
            $bots = $page === 'bots';
            if ($bots && isset($_GET['id'])) {
                detail($db);
                break;
            }
            $extra = $bots ? ['Status','Zone','Activity'] : ['Region','Last played'];
            table(['Name','Realm','Class','Level','Realm rank','Realm points', ...$extra], roster($db, $bots), true, $bots);
            break;
    }
    $db->exec('COMMIT');
    $db->close();
} catch (Throwable $e) {
    ob_clean();
    http_response_code(503);
    error_log('DAoC dashboard: '.$e->getMessage());
    echo '<p>Saved data unavailable. Check DAOC_DB, PHP SQLite3, database permissions and the server schema.</p>';
}
$content = ob_get_clean();
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=h($title)?> · DAoC</title>
<link rel="stylesheet" href="/style.css"><script defer src="/table.js"></script>
</head><body>
<header><nav><strong>DAoC</strong>
<?php foreach ($pages as $key=>$name): ?>
<a href="?page=<?=$key?>" <?=$key === $page ? 'aria-current="page"' : ''?>><?=$name?></a>
<?php endforeach ?>
</nav></header>
<main><div class="heading"><h1><?=$title?></h1><span><?= $page === 'live' ? 'Read only · Polls every 10 seconds' : 'Read only · Saved state' ?></span></div>
<?php if ($page === 'live'): ?>
<section id="live"><?=$content?></section>
<noscript>Refresh manually to see new updates.</noscript>
<?php else: ?>
<?=$content?>
<footer>Refresh to read the latest save. Online flags may be stale after a shutdown.</footer>
<?php endif ?>
</main></body></html>
