<?php

/**
 * The server process of FakeRouter: php fake-router.php <address> <record file> <base64 JSON of the replies> [<TLS>].
 *
 * <TLS> is either `anonymous <file with DH parameters>`, or the certificate files for the connections in turn (the last
 * one stays for the rest). Without it the server speaks plain HTTP.
 *
 * One process serves all connections, because cURL keeps the old one open while it uses a new one. The replies are
 * given out in the order the requests arrive, whatever the connection; when they run out, the answer is `[]`.
 */

declare(strict_types=1);

// the test stops the process; this is for a test that died
$deadline = microtime(true) + 20;

/** @var array{string, string, string, string} $argv */
[, $address, $recordFile, $script] = $argv;
/** @var list<string> $tls */
$tls = array_slice($argv, 4);
$anonymous = ($tls[0] ?? null) === 'anonymous';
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
/** @var array<int, true> $handshaking */
$handshaking = [];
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
                if ($tls !== []) {
                    stream_set_blocking($client, false);
                    // PHP enables no DH parameters by itself, and without them there is no anonymous cipher
                    $options = $anonymous
                        ? ['ciphers' => 'ADH:@SECLEVEL=0', 'security_level' => 0, 'dh_param' => $tls[1]]
                        : ['local_cert' => $tls[min($connections, count($tls)) - 1]];
                    // HTTP/2 is offered, so a client that would take it sends a request this server records as such
                    $options['alpn_protocols'] = 'h2,http/1.1';
                    foreach ($options as $name => $value) {
                        stream_context_set_option($client, 'ssl', $name, $value);
                    }
                    $handshaking[$connections] = true;
                }
            }
            continue;
        }
        if (isset($handshaking[$id])) {
            $done = @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            if ($done === 0) {
                continue;
            }
            unset($handshaking[$id]);
            if ($done === false) {
                fclose($stream);
                unset($clients[$id]);
                continue;
            }
        }
        $bytes = @fread($stream, 65536);
        // over TLS nothing may be there to read yet, e.g. only a part of a record has arrived
        if ($tls !== [] && $bytes === '' && !feof($stream)) {
            continue;
        }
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
