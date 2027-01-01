<?php
declare(strict_types=1);

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

$file = tempnam(sys_get_temp_dir(), 'diagnostics-');
check($file !== false, 'Temporary database unavailable');
register_shutdown_function(static fn() => unlink($file));
$fixture = new SQLite3($file);
$fixture->enableExceptions(true);
$fixture->exec('CREATE TABLE offline_world_bots (BotId INTEGER PRIMARY KEY, Name, Realm, ClassName,
    Level, IsOnline, IsAlive, IsRetired, ZoneName, Activity, CurrentGoal, LastSavedUtc,
    LastMeaningfulProgressUtc, DeathCount, RecoveryCount)');
$fixture->exec('BEGIN');
$insert = $fixture->prepare("INSERT INTO offline_world_bots VALUES
    (:id, :name, :realm, 'Scout', 10, :online, :alive, :retired, 'Test zone', 'Moving', '<goal>', :saved, :progress, 4, 2)");
$now = time();
$stamp = static fn(int $seconds) => gmdate('Y-m-d\TH:i:s', $now - $seconds).'.1234567Z';
for ($id = 1; $id <= 901; $id++) {
    $insert->bindValue(':id', $id);
    $insert->bindValue(':name', $id === 1 ? '<Bot>' : "Bot-$id");
    $insert->bindValue(':realm', 1 + ($id - 1) % 3);
    $insert->bindValue(':online', (int)($id !== 3));
    $insert->bindValue(':alive', (int)($id !== 4));
    $insert->bindValue(':retired', (int)($id === 901));
    $insert->bindValue(':saved', $stamp(match ($id) { 2=>86400, 5=>-3600, default=>60 }));
    $insert->bindValue(':progress', match ($id) {
        1, 3, 4, 901=>$stamp(2760), 2=>$stamp(86460), 6=>'', 7=>'2026-02-30T12:00:00Z',
        8=>$stamp(30), 9=>$stamp(2759), 10=>$stamp(7200), default=>$stamp(90)
    });
    $insert->execute()->finalize();
}
$fixture->exec('COMMIT');
$before = hash_file('sha256', $file);
putenv('DAOC_DB='.$file);
$_GET = ['page'=>'diagnostics'];
ob_start();
require dirname(__DIR__).'/public/index.php';
$html = ob_get_clean();
check(substr_count($html, '?page=bots&amp;id=') === 900, 'Roster size');
check(!str_contains($html, 'Bot-901'), 'Retired row');
check(str_contains($html, 'Gaps ≥ 45 min</dt><dd>2<'), 'Gap total');
check(str_contains($html, 'Unknown gaps (online)</dt><dd>4<'), 'Unknown timestamps');
check(str_contains($html, 'Marked dead</dt><dd>1<'), 'Death status');
check(str_contains($html, '&lt;Bot&gt;</a></td><td>45</td>') && str_contains($html, '&lt;goal&gt;'), 'Escaping and threshold');
check(str_contains($html, 'Bot-2</a></td><td>1</td>'), 'Old save age excluded from gap');
check(strpos($html, 'Bot-10</a>') < strpos($html, '&lt;Bot&gt;'), 'Longest gap first');
check(substr_count($html, 'Scout</td><td>300</td><td>300</td>') === 3, 'Realm and level groups');
$_GET = ['minutes'=>'46', 'gaps'=>'1'];
ob_start();
diagnostics($fixture, $now);
$filtered = ob_get_clean();
check(substr_count($filtered, '?page=bots&amp;id=') === 1 && str_contains($filtered, 'Bot-10</a>'), 'Gap filter');
check(hash_file('sha256', $file) === $before, 'Fixture changed');
$fixture->exec('DELETE FROM offline_world_bots');
ob_start();
diagnostics($fixture, $now);
check(str_contains(ob_get_clean(), 'No non-retired bots'), 'Empty roster');
echo "Diagnostics smoke test passed\n";
