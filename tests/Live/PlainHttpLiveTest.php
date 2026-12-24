<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\Mikrotik\Rest\RestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

#[Group('live')]
#[Large]
final class PlainHttpLiveTest extends LiveTestCase
{
    public function testPlainHttpWorksSinceRouterOs79(): void
    {
        if (version_compare($this->env->chrVersion, '7.9', '<')) {
            $this->expectException(ProtocolException::class);
        }

        $client = new Client($this->rest(new RestOptions(https: false, port: $this->env->httpPort)));

        self::assertSame(self::identity($this->api()), self::identity($client));
    }
}
