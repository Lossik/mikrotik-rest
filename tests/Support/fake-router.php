<?php

/**
 * The server process of FakeRouter: php fake-router.php <address> <record file> <base64 JSON of the replies>.
 *
 * One process serves all connections, because cURL keeps the old one open while it uses a new one. The replies are
 * given out in the order the requests arrive, whatever the connection; when they run out, the answer is `[]`.
 */

declare(strict_types=1);

// the test stops the process; this is for a test that died
$deadline = microtime(true) + 20;

/** @var array{string, string, string, string} $argv */
[, $address, $recordFile, $script] = $argv;
/** @var list<array{bytes: string, drip: bool, close: bool}> $replies */
$replies = json_decode((string) base64_decode($script, true), true, 512, JSON_THROW_ON_ERROR);

$server = stream_socket_server('tcp://' . $address . ':0');
if ($server === false) {
    exit(1);
}
echo 'PORT ', substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

/** @var array<int, resource> $clients */
$clients = [];
/** @var array<int, string> $received */
$received = [];
/** @var array<int, string> $dripping */
$dripping = [];
$connections = 0;

while (microtime(true) < $deadline) {
    $read = [0 => $server] + $clients;
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 50_000) === false) {
        exit(1);
    }
    foreach ($dripping as $id => $bytes) {
        if (isset($clients[$id]) && $bytes !== '') {
            @fwrite($clients[$id], $bytes[0]);
            $dripping[$id] = substr($bytes, 1);
        }
    }
    foreach ($read as $id => $stream) {
        if ($id === 0) {
            $client = stream_socket_accept($server);
            if ($client !== false) {
                $clients[++$connections] = $client;
                $received[$connections] = '';
            }
            continue;
        }
        $bytes = @fread($stream, 65536);
        if ($bytes === false || $bytes === '') {
            fclose($stream);
            unset($clients[$id]);
            continue;
        }
        $received[$id] .= $bytes;
        $headLength = strpos($received[$id], "\r\n\r\n");
        if ($headLength === false) {
            continue;
        }
        $head = substr($received[$id], 0, $headLength);
        $body = substr($received[$id], $headLength + 4);
        if (preg_match('/^Content-Length: (\d+)/mi', $head, $m) === 1 && strlen($body) < (int) $m[1]) {
            continue;
        }
        $received[$id] = '';
        // before the reply, so that the record is complete once the client has its result
        file_put_contents($recordFile, json_encode([
            'connection' => $id,
            'head' => base64_encode($head),
            'body' => base64_encode($body),
        ], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);

        $reply = array_shift($replies);
        $bytes = $reply === null
            ? "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\n[]"
            : (string) base64_decode($reply['bytes'], true);
        if ($reply['drip'] ?? false) {
            $dripping[$id] = $bytes;
        } elseif ($bytes !== '') {
            fwrite($stream, $bytes);
        }
        if ($reply['close'] ?? false) {
            fclose($stream);
            unset($clients[$id]);
        }
    }
}
