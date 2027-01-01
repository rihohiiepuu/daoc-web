<?php
declare(strict_types=1);
// Run as the game owner via systemd. Never let the web worker use admin.sock.
if (PHP_SAPI !== 'cli' || $argc !== 3) exit(1);

function request($socket, int $id, string $op, array $args = []): ?array {
    $request = ['id'=>$id, 'op'=>$op];
    if ($args) $request['args'] = $args;
    $line = json_encode($request, JSON_THROW_ON_ERROR)."\n";
    if (fwrite($socket, $line) !== strlen($line)) throw new RuntimeException('Request failed');
    $reply = fgets($socket, 16 * 1024 * 1024);
    if (!$reply || !str_ends_with($reply, "\n")) throw new RuntimeException('Incomplete response');
    $data = json_decode($reply, true, 32, JSON_THROW_ON_ERROR);
    if (($data['id'] ?? null) !== $id) throw new RuntimeException('Unexpected response');
    return $data['ok'] ? $data['result'] : null;
}

umask(0027);
$snapshot = ['at'=>time(), 'status'=>null, 'bots'=>null, 'rvr'=>null];
$socket = @stream_socket_client('unix://'.$argv[1], $errno, $error, 2);
if ($socket) {
    stream_set_timeout($socket, 3);
    try {
        $snapshot['status'] = request($socket, 1, 'server.status');
        if ($snapshot['status']) {
            $snapshot['bots'] = request($socket, 2, 'bots.list', ['onlineOnly'=>true]);
            $snapshot['rvr'] = request($socket, 3, 'rvr.status');
        }
    } catch (Throwable $e) {
        error_log('DAoC collector: '.$e->getMessage());
    }
    fclose($socket);
}
$json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$tmp = $argv[2].'.next';
if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $argv[2])) exit(1);
