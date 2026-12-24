<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\Query;
use Lossik\DeviceCommunication\UnsupportedOperationException;
use Lossik\Mikrotik\Rest\Tests\Support\FakeRouter;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

#[Medium]
final class ClientOverRestTest extends TestCase
{
    public function testUpdateOfTwoItemsIsOnePrintAndOneSet(): void
    {
        $router = FakeRouter::start(FakeRouter::reply(200, '[{".id":"*1"},{".id":"*2"}]'));
        $menu = (new Client($router->connect()))->menu('/ip/address');

        $updated = $menu->update(Query::where('interface', 'ether1'), ['comment' => 'x']);

        self::assertSame(2, $updated);
        self::assertSame(
            [
                ['POST /rest/ip/address/print HTTP/1.1', '{".query":["interface=ether1"],".proplist":[".id"]}'],
                ['POST /rest/ip/address/set HTTP/1.1', '{".id":"*1,*2","comment":"x"}'],
            ],
            array_map(static fn (array $request): array => [$request['line'], $request['body']], $router->commands()),
        );
    }

    public function testListenIsRefusedBeforeSending(): void
    {
        $router = FakeRouter::start();
        $menu = (new Client($router->connect()))->menu('/ip/address');

        try {
            $menu->listen(static fn (): bool => false);
            self::fail('listen was not refused');
        } catch (UnsupportedOperationException) {
        }

        self::assertSame([], $router->commands());
    }
}
