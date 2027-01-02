<?php
declare(strict_types=1);

ob_start(); // Keep headers writable for 404 checks.
require __DIR__.'/diagnostics.php';
ini_set('display_errors', '1');
require dirname(__DIR__).'/collector/history.php';

$history = tempnam(sys_get_temp_dir(), 'history-');
check($history !== false, 'Temporary history unavailable');
register_shutdown_function(static fn() => unlink($history));
putenv('DAOC_HISTORY='.$history);
$_GET = ['page'=>'diagnostics', 'hours'=>'1'];
function historyPage(SQLite3 $db, int $at): string {
    ob_start();
    diagnostics($db, $at);
    return ob_get_clean();
}

check(str_contains(historyPage($fixture, $now), 'history file is empty'), 'Empty history');
putenv('DAOC_HISTORY='.$file);
check(str_contains(historyPage($fixture, $now), 'lacks the WebUI history identifier'), 'Wrong database');
putenv('DAOC_HISTORY='.$history);
$fixture->exec('ALTER TABLE offline_world_bots ADD COLUMN Experience INTEGER DEFAULT 100;
    ALTER TABLE offline_world_bots ADD COLUMN RealmPoints INTEGER DEFAULT 50');
$fixture->exec("WITH RECURSIVE ids(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM ids WHERE n<901)
    INSERT INTO offline_world_bots (BotId, Name, Realm, ClassName, Level, IsRetired, DeathCount, RecoveryCount, LastSavedUtc)
    SELECT n, 'Test-'||n, 1, 'Scout', 10, n=901, 4, 2, '2026-01-01T10:00:00Z' FROM ids");
$hash = hash_file('sha256', $file);
try {
    collectHistory($file, $file, $now);
    check(false, 'Accepted game file as history');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'separate'), 'Wrong file guard');
}
check(collectHistory($file, $history, $now - 8*86400) === 900, 'Retired records');
collectHistory($file, $history, $now - 3600);
check(hash_file('sha256', $file) === $hash, 'Source modified');
clearstatcache(true, $history);
$single = historyPage($fixture, $now);
check(str_contains($single, 'Two samples') && str_contains($single, 'First snapshot'), 'Single sample');
$fixture->exec("UPDATE offline_world_bots SET Experience=1234, RealmPoints=49, Level=11, DeathCount=6,
    RecoveryCount=3, LastSavedUtc='2026-01-01T10:59:00Z' WHERE BotId=1;
    UPDATE offline_world_bots SET IsRetired=0 WHERE BotId=901");
collectHistory($file, $history, $now);
$html = historyPage($fixture, $now);
check(str_contains($html, 'Snapshots retained</dt><dd>2<'), 'Retained samples');
check(str_contains($html, 'Bots in latest snapshot</dt><dd>901<'), 'Latest sample count');
check(str_contains($html, 'More than ten minutes'), 'Collection gap');
check(str_contains(historyPage($fixture, $now-60), 'ahead of the dashboard clock'), 'Future sample');
check(str_contains($html, '900 / 901'), 'Missing baseline');
check(str_contains($html, 'Test-1</a></td><td>1</td><td>1,134</td><td>-1</td><td>2</td><td>1</td>'), 'Signed deltas');
check(str_contains($html, 'Gained XP</dt><dd>1<'), 'XP total');
check(str_contains(historyPage($fixture, $now+1000), 'stale'), 'Stale history');
$_GET['hours'] = '24';
check(str_contains(historyPage($fixture, $now), 'Only part'), 'Partial history');
$_GET['id'] = '1';
$timeline = historyPage($fixture, $now);
check(str_contains($timeline, 'Test-1 · Progression timeline'), 'Bot selection');
check(str_contains($timeline, 'hours=6&amp;id=1'), 'Window switch retains bot');
check(str_contains($timeline, 'Gap · 60 min</td><td>11</td><td>1,134</td><td>-1</td>'), 'Timeline changes');
check(str_contains($timeline, 'M5 145M995 5'), 'Chart breaks across missing collections');
$_GET['id'] = '2';
check(str_contains(historyPage($fixture, $now), 'Saved XP · 100 to 100'), 'Flat XP');
$_GET['id'] = '901';
check(str_contains(historyPage($fixture, $now), 'Only one sample'), 'New bot');
$_GET['id'] = '-1';
check(str_contains(historyPage($fixture, $now), 'Bot not found') && http_response_code() === 404, 'Invalid bot');
http_response_code(200);
unset($_GET['id']);
$fixture->exec('UPDATE offline_world_bots SET Experience=NULL WHERE BotId=900');
try {
    collectHistory($file, $history, $now+300);
    throw new LogicException('Invalid sample accepted');
} catch (Exception $error) {
    check(str_contains($error->getMessage(), 'NOT NULL'), 'Unexpected failure');
}
$read = new SQLite3($history, SQLITE3_OPEN_READONLY);
check($read->querySingle('SELECT count(*) FROM samples') === 2, 'Retention or rollback failed');
check($read->querySingle('SELECT count(*) FROM stats') === 1801, 'Orphan or partial stats');
$fixture->exec('UPDATE offline_world_bots SET Experience=100 WHERE BotId=900');
collectHistory($file, $history, $now+300);
$_GET['id'] = '1';
check(str_contains(historyPage($fixture, $now+300), 'L995 5'), 'Chart connects adjacent samples');
check(str_contains(historyPage($fixture, $now+300), 'Last interval</dt><dd>5 min'), 'Normal cadence');
$fixture->exec('UPDATE offline_world_bots SET IsRetired=1');
collectHistory($file, $history, $now+600);
check(str_contains(historyPage($fixture, $now+600), 'contains no non-retired bots'), 'Empty collection');
ob_end_flush();
echo "History smoke test passed\n";
