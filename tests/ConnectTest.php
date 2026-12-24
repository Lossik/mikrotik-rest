<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests;

use Lossik\DeviceCommunication\AuthenticationException;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\TrapException;
use Lossik\Mikrotik\Rest\RestOptions;
use Lossik\Mikrotik\Rest\RestTransport;
use Lossik\Mikrotik\Rest\Tests\Support\FakeRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * RestTransport::connect(): the login and the refused arguments.
 *
 * @phpstan-import-type Reply from FakeRouter
 */
#[Medium]
final class ConnectTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hosts(): iterable
    {
        yield 'name' => ['127.0.0.1', 'localhost', 'localhost'];
        yield 'IPv4' => ['127.0.0.1', '127.0.0.1', '127.0.0.1'];
        yield 'IPv6' => ['[::1]', '::1', '[::1]'];
        yield 'IPv6 in brackets' => ['[::1]', '[::1]', '[::1]'];
    }

    #[DataProvider('hosts')]
    public function testLoginIsVerifiedByOneRequest(string $address, string $host, string $hostInUrl): void
    {
        if ($address === '[::1]' && @stream_socket_server('tcp://[::1]:0') === false) {
            self::markTestSkipped('No IPv6 loopback on this machine');
        }
        $router = FakeRouter::startOn($address, FakeRouter::reply(200, '[{"name":"router"}]'));

        $transport = $router->connect($host);

        self::assertTrue($transport->isOpen());
        $sent = array_map(
            static fn (array $request): array => [
                $request['line'],
                $request['headers']['Host'] ?? null,
                $request['headers']['Authorization'] ?? null,
            ],
            $router->requests(),
        );
        self::assertSame([[
            'POST /rest/system/identity/print HTTP/1.1',
            $hostInUrl . ':' . $router->port,
            'Basic ' . base64_encode('admin:se:cret-password'),
        ]], $sent);
    }

    /**
     * @return iterable<string, array{Reply, class-string<\Throwable>}>
     */
    public static function failedLogins(): iterable
    {
        yield 'wrong password' => [
            FakeRouter::reply(401, '{"error":401,"message":"Unauthorized"}'),
            AuthenticationException::class,
        ];
        yield 'not the REST API' => [FakeRouter::reply(404, '<html></html>'), ProtocolException::class];
        yield 'missing policy' => [
            FakeRouter::reply(
                500,
                '{"detail":"std failure: not allowed (9)","error":500,"message":"Internal Server Error"}',
            ),
            TrapException::class,
        ];
    }

    /**
     * @param Reply $reply
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('failedLogins')]
    public function testFailedLoginIsThrown(array $reply, string $exception): void
    {
        $router = FakeRouter::startWithLogin($reply);

        $this->expectException($exception);

        $router->connect();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusedArguments(): iterable
    {
        yield 'colon in the user name' => ['127.0.0.1', 'ad:min', 'x'];
        yield 'NUL in the user name' => ['127.0.0.1', "ad\x00min", 'x'];
        yield 'NUL in the password' => ['127.0.0.1', 'admin', "x\x00y"];
        yield 'host with a port' => ['10.0.0.1:80', 'admin', 'x'];
        yield 'bracketed IPv6 with a port' => ['[::1]:80', 'admin', 'x'];
        yield 'brackets around another host' => ['[10.0.0.1]', 'admin', 'x'];
        yield 'host with a path' => ['a/b', 'admin', 'x'];
        yield 'empty host' => ['', 'admin', 'x'];
    }

    #[DataProvider('refusedArguments')]
    public function testArgumentsThatCannotBeSentAreRefused(string $host, string $user, string $password): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RestTransport::connect($host, $user, $password, new RestOptions(https: false));
    }

    public function testProxyOfTheEnvironmentIsNotUsed(): void
    {
        $proxy = FakeRouter::start();
        $router = FakeRouter::start();
        $previous = [];
        foreach (['http_proxy' => 'http://127.0.0.1:' . $proxy->port, 'no_proxy' => '', 'NO_PROXY' => ''] as $k => $v) {
            $previous[$k] = getenv($k);
            putenv("$k=$v");
        }
        try {
            $router->connect();
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "$name=$value");
            }
        }

        self::assertSame([], $proxy->requests());
        self::assertCount(1, $router->requests());
    }

    public function testNothingIsSentWhenCurlRefusesAnOption(): void
    {
        $router = FakeRouter::start();
        $ignoreArguments = (string) ini_set('zend.exception_ignore_args', '0');

        try {
            // longer than the 8 MB cURL takes for a string option
            RestTransport::connect(
                '127.0.0.1',
                'admin',
                str_repeat('x', 8_000_001),
                new RestOptions(https: false, port: $router->port),
            );
            self::fail('connect() succeeded');
        } catch (ConnectionException $e) {
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArguments);
        }

        self::assertSame([], $router->requests());
        // here the password is inside the options of cURL
        // not assertStringNotContainsString(): a failure would print all 8 MB
        self::assertFalse(str_contains(self::argumentsInTrace($e), str_repeat('x', 100)), 'The trace has the password');
    }

    public function testExceptionDoesNotCarryThePassword(): void
    {
        $router = FakeRouter::startWithLogin(FakeRouter::reply(401, '{}'));
        // PHP can be configured to leave the arguments out of all traces
        $ignoreArguments = (string) ini_set('zend.exception_ignore_args', '0');
        try {
            $router->connect();
            self::fail('The login was accepted');
        } catch (AuthenticationException $e) {
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArguments);
        }

        $arguments = self::argumentsInTrace($e);
        self::assertStringContainsString(FakeRouter::USER, $arguments);
        self::assertStringNotContainsString(FakeRouter::PASSWORD, $arguments);
    }

    private static function argumentsInTrace(\Throwable $e): string
    {
        $arguments = '';
        foreach ($e->getTrace() as $frame) {
            if (($frame['class'] ?? null) === RestTransport::class) {
                $arguments .= print_r($frame['args'] ?? [], true);
            }
        }

        return $arguments;
    }
}
