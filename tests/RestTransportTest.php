<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests;

use Lossik\DeviceCommunication\AuthenticationException;
use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\Query;
use Lossik\DeviceCommunication\Result;
use Lossik\DeviceCommunication\TrapException;
use Lossik\DeviceCommunication\UnsupportedOperationException;
use Lossik\Mikrotik\Rest\Tests\Support\FakeRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * Commands, responses and errors of the REST API.
 */
#[Medium]
final class RestTransportTest extends TestCase
{
    private const HTML = '<html><body>Not here</body></html>';

    /**
     * @return iterable<string, array{Command, string, string}>
     */
    public static function commands(): iterable
    {
        yield 'print with a query and a proplist' => [
            new Command(
                '/ip/address',
                'print',
                query: Query::and(Query::where('interface', 'ether1'), Query::not(Query::has('disabled'))),
                proplist: ['.id', 'address'],
            ),
            '/rest/ip/address/print',
            '{".query":["interface=ether1","disabled","#!","#&"],".proplist":[".id","address"]}',
        ];
        yield 'add' => [
            new Command('/ip/address', 'add', ['address' => '10.0.0.1/24', 'interface' => 'ether1']),
            '/rest/ip/address/add',
            '{"address":"10.0.0.1/24","interface":"ether1"}',
        ];
        yield 'set of two items' => [
            new Command('/ip/address', 'set', ['.id' => '*1,*2', 'comment' => '']),
            '/rest/ip/address/set',
            '{".id":"*1,*2","comment":""}',
        ];
        yield 'menu written with a space' => [new Command('ip address', 'print'), '/rest/ip/address/print', '{}'];
        yield 'root menu' => [
            new Command('/', 'ping', ['address' => '10.0.0.1', 'count' => '1']),
            '/rest/ping',
            '{"address":"10.0.0.1","count":"1"}',
        ];
        yield 'quote, new line and a byte that is not UTF-8' => [
            new Command('/ip/address', 'add', ['comment' => "a\"b\n\xF8"]),
            '/rest/ip/address/add',
            "{\"comment\":\"a\\\"b\\n\xF8\"}",
        ];
        yield 'numeric attribute name' => [
            new Command('/ip/address', 'set', self::attribute('0', 'a')),
            '/rest/ip/address/set',
            '{"0":"a"}',
        ];
        yield 'dots in the menu are not resolved' => [
            new Command('/ip/../user', 'print'),
            '/rest/ip/../user/print',
            '{}',
        ];
        yield 'characters with a meaning in a URL' => [
            new Command('/ip/a?b', 'print#/x'),
            '/rest/ip/a%3Fb/print%23%2Fx',
            '{}',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function attribute(string $name, string $value): array
    {
        return [$name => $value];
    }

    #[DataProvider('commands')]
    public function testCommandIsSentAsOneRequest(Command $command, string $path, string $body): void
    {
        $router = FakeRouter::start();

        $router->connect()->execute($command);

        $sent = array_map(
            static fn (array $request): array => [
                $request['line'],
                $request['headers']['Content-Type'] ?? null,
                $request['body'],
            ],
            $router->commands(),
        );
        self::assertSame([['POST ' . $path . ' HTTP/1.1', 'application/json', $body]], $sent);
    }

    public function testBigBodyIsSentWithoutAskingToContinue(): void
    {
        $router = FakeRouter::start();
        $source = str_repeat('a', 1_100_000);

        // above 1 MB cURL would add `Expect: 100-continue` on its own
        $router->connect()->execute(new Command('/system/script', 'add', ['source' => $source]));

        $request = $router->commands()[0];
        self::assertSame(
            [null, strlen('{"source":""}') + strlen($source)],
            [$request['headers']['Expect'] ?? null, strlen($request['body'])],
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function valuesThatAreNotStrings(): iterable
    {
        yield 'a number' => [1500];
        yield 'a list' => [['*1', '*2']];
    }

    #[DataProvider('valuesThatAreNotStrings')]
    public function testAttributeThatIsNotAStringIsNotSent(mixed $value): void
    {
        $router = FakeRouter::start();
        $transport = $router->connect();

        try {
            /** @phpstan-ignore argument.type */
            $transport->execute(new Command('/x', 'set', ['.id' => $value]));
            self::fail('The value was accepted');
        } catch (\TypeError) {
        }

        self::assertSame([], $router->commands());
    }

    public function testRedirectIsNotFollowed(): void
    {
        $router = FakeRouter::start(
            FakeRouter::raw("HTTP/1.1 307 X\r\nLocation: /elsewhere\r\nContent-Length: 0\r\n\r\n"),
        );
        $transport = $router->connect();

        try {
            $transport->execute(new Command('/x', 'add'));
            self::fail('The redirect was accepted');
        } catch (ProtocolException) {
        }

        self::assertCount(1, $router->commands());
    }

    /**
     * @return iterable<string, array{Command}>
     */
    public static function unsupportedCommands(): iterable
    {
        yield 'query key that reads as another query' => [
            new Command('/user', 'print', query: Query::has('name=admin')),
        ];
        yield 'query with another verb than print' => [
            new Command('/user', 'remove', query: Query::where('name', 'x')),
        ];
    }

    #[DataProvider('unsupportedCommands')]
    public function testUnsupportedCommandIsRefusedBeforeSending(Command $command): void
    {
        $router = FakeRouter::start();
        $transport = $router->connect();

        try {
            $transport->execute($command);
            self::fail('The command was not refused');
        } catch (UnsupportedOperationException) {
        }

        self::assertSame([], $router->commands());
        self::assertTrue($transport->isOpen());
    }

    /**
     * @return iterable<string, array{string, Result}>
     */
    public static function responses(): iterable
    {
        yield 'rows' => [
            '[{".id":"*1","name":"a"},{".id":"*2","name":"b"}]',
            new Result([['.id' => '*1', 'name' => 'a'], ['.id' => '*2', 'name' => 'b']]),
        ];
        yield 'no rows' => ['[]', new Result([])];
        yield 'an empty object is not a row' => ['[{}]', new Result([])];
        yield 'an empty object alone' => ['{}', new Result([])];
        yield 'ret' => ['{"ret":"*1A"}', new Result([], '*1A')];
        yield 'a new line after the JSON' => ["{\"ret\":\"*1A\"}\r\n", new Result([], '*1A')];
        yield 'one object' => ['{"name":"router","ret":"x"}', new Result([['name' => 'router', 'ret' => 'x']])];
        yield 'raw control character' => ["[{\"comment\":\"a\x01b\"}]", new Result([['comment' => "a\x01b"]])];
        yield 'byte that is not UTF-8' => ["[{\"comment\":\"a\xF8b\"}]", new Result([['comment' => "a\xF8b"]])];
    }

    #[DataProvider('responses')]
    public function testResponseIsReturnedAsResult(string $body, Result $expected): void
    {
        $router = FakeRouter::start(FakeRouter::reply(200, $body));

        self::assertEquals($expected, $router->connect()->execute(new Command('/x', 'print')));
    }

    /**
     * @return iterable<string, array{int, string, string, array<string, string>}>
     */
    public static function traps(): iterable
    {
        yield 'with a detail' => [
            400,
            '{"detail":"no such command","error":400,"message":"Bad Request"}',
            'no such command',
            ['detail' => 'no such command', 'error' => '400', 'message' => 'Bad Request'],
        ];
        yield 'without a detail' => [
            404,
            '{"error":404,"message":"Not Found"}',
            'Not Found',
            ['error' => '404', 'message' => 'Not Found'],
        ];
    }

    /**
     * @param array<string, string> $trap
     */
    #[DataProvider('traps')]
    public function testErrorOfTheRouterLeavesTheTransportUsable(
        int $status,
        string $body,
        string $message,
        array $trap,
    ): void {
        $router = FakeRouter::start(FakeRouter::reply($status, $body), FakeRouter::reply(200, '{"ret":"*1"}'));
        $transport = $router->connect();

        try {
            $transport->execute(new Command('/x', 'add'));
            self::fail('The error was not thrown');
        } catch (TrapException $e) {
            self::assertSame([$message, null, [$trap]], [$e->getMessage(), $e->category, $e->traps()]);
        }

        self::assertTrue($transport->isOpen());
        self::assertSame('*1', $transport->execute(new Command('/x', 'add'))->ret);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unauthorizedBodies(): iterable
    {
        yield 'JSON' => ['{"error":401,"message":"Unauthorized"}'];
        yield 'HTML' => [self::HTML];
    }

    #[DataProvider('unauthorizedBodies')]
    public function testUnauthorizedLeavesTheTransportUsable(string $body): void
    {
        $router = FakeRouter::start(FakeRouter::reply(401, $body), FakeRouter::reply(200, '{"ret":"*1"}'));
        $transport = $router->connect();

        try {
            $transport->execute(new Command('/x', 'add'));
            self::fail('The error was not thrown');
        } catch (AuthenticationException) {
        }

        self::assertTrue($transport->isOpen());
        self::assertSame('*1', $transport->execute(new Command('/x', 'add'))->ret);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function unexpectedResponses(): iterable
    {
        yield 'HTML 200' => [200, self::HTML];
        yield 'HTML 403' => [403, self::HTML];
        yield 'HTML 404' => [404, self::HTML];
        yield 'HTML 501' => [501, self::HTML];
        yield 'invalid JSON' => [200, '[{"a":"b"'];
        yield 'JSON that is not an object or a list' => [200, '"a"'];
        yield 'list of strings' => [200, '["a"]'];
        yield 'value that is not a string' => [200, '[{"a":1}]'];
        yield 'ret that is not a string' => [200, '{"ret":null}'];
        yield 'error that is a list' => [400, '[]'];
        yield 'character that is not a byte in a value' => [200, '[{"a":"\u0100"}]'];
        yield 'character that is not a byte in a name' => [200, '[{"\u20ac":"a"}]'];
    }

    #[DataProvider('unexpectedResponses')]
    public function testUnexpectedResponseClosesTheTransport(int $status, string $body): void
    {
        $router = FakeRouter::start(FakeRouter::reply($status, $body));
        $transport = $router->connect();

        try {
            $transport->execute(new Command('/x', 'print'));
            self::fail('The response was accepted');
        } catch (ProtocolException $e) {
            self::assertStringContainsString("HTTP $status", $e->getMessage());
        }

        self::assertFalse($transport->isOpen());
    }

    public function testClosedTransportSendsNothing(): void
    {
        $router = FakeRouter::start();
        $transport = $router->connect();
        self::assertTrue($transport->isOpen());

        $transport->close();
        $transport->close();

        self::assertFalse($transport->isOpen());
        try {
            $transport->execute(new Command('/x', 'print'));
            self::fail('A closed transport executed a command');
        } catch (ConnectionException) {
        }
        self::assertSame([], $router->commands());
    }
}
