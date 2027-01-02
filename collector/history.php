<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

function collectHistory(string $source, string $destination, int $at): int {
    try {
        $game = new SQLite3($source, SQLITE3_OPEN_READONLY);
    } catch (Exception $e) {
        throw new RuntimeException("Cannot open game database for reading: ".$e->getMessage(), 0, $e);
    }
    $game->enableExceptions(true);
    $game->busyTimeout(1500);
    $game->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON');
    // Finish reading the game before taking a write lock on history.
    $result = $game->query('SELECT BotId, IsRetired, Level, Experience, RealmPoints, DeathCount,
        RecoveryCount, LastSavedUtc FROM offline_world_bots');
    $bots = [];
    while ($row = $result->fetchArray(SQLITE3_NUM)) {
        if (!filter_var($row[1], FILTER_VALIDATE_BOOLEAN)) $bots[] = $row;
    }
    $game->close();

    if (file_exists($destination)) {
        $src = stat($source);
        $dst = stat($destination);
        if (!$src || !$dst || ($src['dev'] === $dst['dev'] && $src['ino'] === $dst['ino'])) {
            throw new RuntimeException('Use a separate history file');
        }
    }
    try {
        $history = new SQLite3($destination);
    } catch (Exception $e) {
        throw new RuntimeException("Cannot open history database for writing: ".$e->getMessage(), 0, $e);
    }
    $history->enableExceptions(true);
    $history->busyTimeout(3000);
    try {
        $history->exec('PRAGMA trusted_schema=OFF');
        // Never initialize or prune an unrelated SQLite file, including the game DB.
        $app = $history->querySingle('PRAGMA application_id');
        if ($app !== 0x44414F43 && ($app !== 0 || $history->querySingle('SELECT count(*) FROM sqlite_schema') !== 0)) {
            throw new RuntimeException('Unexpected history database');
        }
        $history->exec('PRAGMA foreign_keys=ON; BEGIN IMMEDIATE;
            PRAGMA application_id=0x44414F43;
            CREATE TABLE IF NOT EXISTS samples (at INTEGER PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS stats (
                at INTEGER REFERENCES samples(at) ON DELETE CASCADE,
                bot INTEGER, level INTEGER NOT NULL, xp INTEGER NOT NULL, rp INTEGER NOT NULL,
                deaths INTEGER NOT NULL, recoveries INTEGER NOT NULL, saved TEXT,
                PRIMARY KEY (at, bot)
            ) WITHOUT ROWID');
        $sample = $history->prepare('INSERT INTO samples VALUES (:at)');
        $sample->bindValue(':at', $at, SQLITE3_INTEGER);
        $sample->execute()->finalize();
        $insert = $history->prepare('INSERT INTO stats VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($bots as [$id, , $level, $xp, $rp, $deaths, $recoveries, $saved]) {
            $insert->reset();
            foreach ([$at, $id, $level, $xp, $rp, $deaths, $recoveries, $saved] as $i=>$value) {
                $insert->bindValue($i + 1, $value);
            }
            $insert->execute()->finalize();
        }
        $prune = $history->prepare('DELETE FROM samples WHERE at < :cutoff');
        $prune->bindValue(':cutoff', $at - 7 * 86400, SQLITE3_INTEGER);
        $prune->execute()->finalize();
        $history->exec('COMMIT');
    } finally {
        $history->close();
    }
    return count($bots);
}

if (realpath($argv[0]) === __FILE__) {
    umask(0027);
    if ($argc !== 3) {
        fwrite(STDERR, "Usage: php history.php GAME_DB HISTORY_DB\n");
        exit(1);
    }
    try {
        $count = collectHistory($argv[1], $argv[2], time());
        echo "History snapshot saved for $count bots\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "History collection failed: ".$e->getMessage()."\n");
        exit(1);
    }
}
