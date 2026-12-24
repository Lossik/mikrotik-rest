<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use Lossik\DeviceCommunication\AuthenticationException;
use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\Query;
use Lossik\DeviceCommunication\TrapException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * What the router refuses: a login, a command without the policy for it, a menu it does not have.
 */
#[Group('live')]
#[Large]
final class RefusalLiveTest extends LiveTestCase
{
    /**
     * The only wrong password of the suite: after several of them RouterOS refuses right ones for a while too.
     */
    public function testWrongPasswordIsAnAuthenticationException(): void
    {
        $this->expectException(AuthenticationException::class);

        $this->rest(password: 'not-' . $this->env->password);
    }

    public function testReadOnlyUserCanPrintButNotSet(): void
    {
        $api = $this->api();
        $before = self::identity($api);
        $password = bin2hex(random_bytes(8));

        try {
            $api->menu('/user/group')->add(['name' => self::TAG, 'policy' => 'read,api,rest-api']);
            $api->menu('/user')->add(['name' => self::TAG, 'group' => self::TAG, 'password' => $password]);
            $transport = $this->rest(user: self::TAG, password: $password);
            $client = new Client($transport);
            self::assertSame($before, self::identity($client));

            try {
                $client->menu('/system/identity')->run('set', ['name' => self::TAG]);
                self::fail('A user without the policy write changed the router');
            } catch (TrapException $e) {
                self::assertSame('not enough permissions (9)', $e->getMessage());
            }

            self::assertTrue($transport->isOpen());
            self::assertSame($before, self::identity($api));
        } finally {
            $api->menu('/system/identity')->run('set', ['name' => $before[0]['name']]);
            $api->menu('/user')->delete(Query::where('name', self::TAG));
            $api->menu('/user/group')->delete(Query::where('name', self::TAG));
        }
    }

    public function testUnknownMenuHasTheMessageOfTheApiWithoutItsCategory(): void
    {
        $transport = $this->rest();

        $overApi = self::trapOfUnknownMenu($this->api());
        $overRest = self::trapOfUnknownMenu(new Client($transport));

        self::assertSame($overApi->getMessage(), $overRest->getMessage());
        self::assertNull($overRest->category);
        self::assertTrue($transport->isOpen());
    }

    private static function trapOfUnknownMenu(Client $client): TrapException
    {
        try {
            $client->menu('/ip/nonexistent')->print();
        } catch (TrapException $e) {
            return $e;
        }
        self::fail('The router printed a menu it does not have');
    }
}
