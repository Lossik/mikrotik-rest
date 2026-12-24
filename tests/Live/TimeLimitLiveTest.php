<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\TrapException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

#[Group('live')]
#[Large]
final class TimeLimitLiveTest extends LiveTestCase
{
    /**
     * RouterOS ends a REST command after about 60 s. Its answer has to arrive within the default responseTimeout,
     * otherwise this is a TimeoutException and the transport is closed.
     */
    public function testCommandEndedByTheRouterLeavesTheTransportUsable(): void
    {
        $client = new Client($this->rest());

        try {
            // without `count` it never ends by itself
            $client->menu('/')->run('ping', ['address' => '127.0.0.1']);
            self::fail('The endless command ended without an error');
        } catch (TrapException $e) {
            self::assertSame('Session closed', $e->getMessage());
        }

        self::assertSame(self::identity($this->api()), self::identity($client));
    }
}
