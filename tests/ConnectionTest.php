<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests;

use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\TimeoutException;
use Lossik\Mikrotik\Rest\Tests\Support\FakeRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * Time limits, lost connections and the use of connections.
 *
 * @phpstan-import-type Reply from FakeRouter
 */
#[Medium]
final class ConnectionTest extends TestCase
{
    /**
     * @return iterable<string, array{float, float}>
     */
    public static function limitsWithSilentHandshake(): iterable
    {
        yield 'shorter than responseTimeout' => [0.5, 60.0];
        yield 'longer than responseTimeout' => [1.0, 0.1];
    }

    #[DataProvider('limitsWithSilentHandshake')]
    public function testSilenceInTheTlsHandshakeRunsOutOfConnectTimeout(float $connect, float $response): void
    {
        $router = FakeRouter::start();
        $started = hrtime(true);

        try {
            $router->connect(https: true, connectTimeout: $connect, responseTimeout: $response);
            self::fail('connect() succeeded without a TLS handshake');
        } catch (TimeoutException $e) {
            self::assertSame('connectTimeout', $e->limit);
        }

        // not cut short by responseTimeout
        self::assertGreaterThan($connect * 0.8, (hrtime(true) - $started) / 1e9);
    }

    /**
     * @return iterable<string, array{string, Reply}>
     */
    public static function slowResponses(): iterable
    {
        $silence = FakeRouter::raw('');
        yield 'silence on a reused connection' => ['print', $silence];
        yield 'silence on a new connection' => ['add', $silence];
        yield 'one byte at a time' => [
            'print',
            FakeRouter::raw("HTTP/1.1 200 OK\r\nContent-Length: 200\r\n\r\n[" . str_repeat(' ', 199), drip: true),
        ];
    }

    /**
     * @param Reply $reply
     */
    #[DataProvider('slowResponses')]
    public function testSlowResponseRunsOutOfResponseTimeout(string $verb, array $reply): void
    {
        $router = FakeRouter::start($reply);
        $transport = $router->connect(connectTimeout: 1.0, responseTimeout: 0.5);

        try {
            $transport->execute(new Command('/x', $verb));
            self::fail('The command succeeded');
        } catch (TimeoutException $e) {
            self::assertSame('responseTimeout', $e->limit);
        }

        self::assertFalse($transport->isOpen());
        try {
            $transport->execute(new Command('/x', 'print'));
            self::fail('A closed transport executed a command');
        } catch (ConnectionException) {
        }
        self::assertCount(1, $router->commands());
    }

    /**
     * @return iterable<string, array{Reply}>
     */
    public static function brokenResponses(): iterable
    {
        yield 'no response' => [FakeRouter::raw('', close: true)];
        yield 'truncated body' => [
            FakeRouter::raw("HTTP/1.1 200 OK\r\nContent-Length: 40\r\n\r\n{\"ret\":\"*1\"}", close: true),
        ];
    }

    /**
     * @param Reply $reply
     */
    #[DataProvider('brokenResponses')]
    public function testLostConnectionClosesTheTransport(array $reply): void
    {
        $router = FakeRouter::start($reply);
        $transport = $router->connect();

        try {
            $transport->execute(new Command('/x', 'add'));
            self::fail('The command succeeded');
        } catch (ConnectionException $e) {
            self::assertSame(ConnectionException::class, $e::class);
        }

        self::assertFalse($transport->isOpen());
        try {
            $transport->execute(new Command('/x', 'print'));
            self::fail('A closed transport executed a command');
        } catch (ConnectionException) {
        }
        self::assertCount(1, $router->commands());
    }

    public function testRefusedConnectionClosesTheTransport(): void
    {
        $router = FakeRouter::start();
        $transport = $router->connect();
        $router->stop();

        try {
            $transport->execute(new Command('/x', 'add'));
            self::fail('The command succeeded');
        } catch (ConnectionException $e) {
            self::assertSame(ConnectionException::class, $e::class);
        }

        self::assertFalse($transport->isOpen());
    }

    public function testChangeIsNotSentAgainWhenTheConnectionIsLost(): void
    {
        $router = FakeRouter::start(FakeRouter::reply(200, '[]'), FakeRouter::raw('', close: true));
        $transport = $router->connect();
        $transport->execute(new Command('/x', 'print'));

        try {
            $transport->execute(new Command('/x', 'add'));
            self::fail('The command succeeded');
        } catch (ConnectionException) {
        }

        self::assertSame(
            ['POST /rest/x/print HTTP/1.1', 'POST /rest/x/add HTTP/1.1'],
            array_column($router->commands(), 'line'),
        );
    }

    public function testPrintsShareOneConnection(): void
    {
        $router = FakeRouter::start();
        $transport = $router->connect();

        $transport->execute(new Command('/x', 'print'));
        $transport->execute(new Command('/x', 'print'));

        self::assertSame([1, 1, 1], array_column($router->requests(), 'connection'));
    }
}
