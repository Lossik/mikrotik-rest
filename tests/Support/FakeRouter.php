<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Support;

use Lossik\Mikrotik\Rest\RestOptions;
use Lossik\Mikrotik\Rest\RestTransport;
use Lossik\Mikrotik\Rest\TlsOptions;

/**
 * An HTTP server in its own process (fake-router.php) that replays the given replies and records the requests.
 *
 * @phpstan-type Reply array{bytes: string, drip: bool, close: bool}
 * @phpstan-type Request array{connection: int, line: string, headers: array<string, string>, body: string}
 */
final class FakeRouter
{
    public const USER = 'admin';

    public const PASSWORD = 'se:cret-password';

    /** @var resource */
    private $process;

    public readonly int $port;

    /**
     * @param list<Reply> $replies
     * @param list<string> $tls
     */
    private function __construct(
        string $address,
        array $replies,
        private readonly string $recordFile,
        array $tls = [],
    ) {
        $script = array_map(
            static fn (array $reply): array => ['bytes' => base64_encode($reply['bytes'])] + $reply,
            $replies,
        );
        $process = proc_open([
            PHP_BINARY,
            __DIR__ . '/fake-router.php',
            $address,
            $recordFile,
            base64_encode(json_encode($script, JSON_THROW_ON_ERROR)),
            ...$tls,
        ], [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new \RuntimeException('Cannot start the fake router');
        }
        $this->process = $process;
        $line = (string) fgets($pipes[1]);
        if (preg_match('/^PORT (\d+)$/', trim($line), $m) !== 1) {
            throw new \RuntimeException('The fake router did not report its port: ' . $line);
        }
        $this->port = (int) $m[1];
    }

    /**
     * A router that accepts the login of RestTransport::connect() and then gives the replies.
     *
     * @param Reply ...$replies
     */
    public static function start(array ...$replies): self
    {
        return self::startWithLogin(self::reply(200, '[{"name":"router"}]'), ...$replies);
    }

    /**
     * @param Reply $login the reply to the first request, i.e. the one of RestTransport::connect()
     * @param Reply ...$replies
     */
    public static function startWithLogin(array $login, array ...$replies): self
    {
        return self::startOn('127.0.0.1', $login, ...$replies);
    }

    /**
     * @param Reply ...$replies
     */
    public static function startOn(string $address, array ...$replies): self
    {
        return new self($address, array_values($replies), self::recordFile());
    }

    /**
     * A router over TLS that accepts every request.
     *
     * @param non-empty-list<string> $certificates the PEM file (certificate and key) for each connection in turn, the
     *                                             last one for all the others
     */
    public static function startTls(array $certificates, string $address = '127.0.0.1'): self
    {
        return new self($address, [], self::recordFile(), $certificates);
    }

    /**
     * A router over TLS without a certificate, i.e. with anonymous Diffie-Hellman only.
     *
     * @param string $dhParameters a PEM file
     */
    public static function startAnonymousTls(string $dhParameters): self
    {
        return new self('127.0.0.1', [], self::recordFile(), ['anonymous', $dhParameters]);
    }

    private static function recordFile(): string
    {
        return (string) tempnam(sys_get_temp_dir(), 'fake-router');
    }

    /**
     * @return Reply
     */
    public static function reply(int $status, string $body): array
    {
        return self::raw(sprintf("HTTP/1.1 %d X\r\nContent-Length: %d\r\n\r\n%s", $status, strlen($body), $body));
    }

    /**
     * @param bool $drip byte by byte, about 50 ms apart
     * @param bool $close close the connection afterwards
     * @return Reply
     */
    public static function raw(string $bytes, bool $drip = false, bool $close = false): array
    {
        return ['bytes' => $bytes, 'drip' => $drip, 'close' => $close];
    }

    public function connect(
        string $host = '127.0.0.1',
        bool $https = false,
        float $connectTimeout = 10.0,
        float $responseTimeout = 75.0,
        ?TlsOptions $tls = null,
    ): RestTransport {
        return RestTransport::connect(
            $host,
            self::USER,
            self::PASSWORD,
            new RestOptions($https, $this->port, $connectTimeout, $responseTimeout, $tls),
        );
    }

    /**
     * @return list<Request> all requests so far, the one of connect() first
     */
    public function requests(): array
    {
        $requests = [];
        foreach ((array) file($this->recordFile, FILE_IGNORE_NEW_LINES) as $json) {
            /** @var array{connection: int, head: string, body: string} $record */
            $record = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
            $lines = explode("\r\n", (string) base64_decode($record['head'], true));
            $line = array_shift($lines);
            $headers = [];
            foreach ($lines as $header) {
                [$name, $value] = explode(': ', $header, 2) + [1 => ''];
                $headers[$name] = $value;
            }
            $requests[] = [
                'connection' => $record['connection'],
                'line' => $line,
                'headers' => $headers,
                'body' => (string) base64_decode($record['body'], true),
            ];
        }

        return $requests;
    }

    /**
     * @return list<Request> the requests after the one of connect()
     */
    public function commands(): array
    {
        return array_slice($this->requests(), 1);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
    }

    public function __destruct()
    {
        $this->stop();
        @unlink($this->recordFile);
    }
}
