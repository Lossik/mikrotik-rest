<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\Query;
use Lossik\Mikrotik\Api\ApiOptions;
use Lossik\Mikrotik\Api\ApiTransport;
use Lossik\Mikrotik\Rest\RestOptions;
use Lossik\Mikrotik\Rest\RestTransport;
use Lossik\Mikrotik\Rest\TlsOptions;
use PHPUnit\Framework\TestCase;

/**
 * Base of the live tests (group `live`, see tools/chr). REST is what they test; the set-up, the true state of the
 * router and the clean-up go over the API.
 *
 * The first test of a run enables the services of REST. After a test only the menus it registered with cleanUpAfter()
 * are cleaned: a fixed list would read menus the test has nothing to do with, and some versions of RouterOS block
 * some menus (DHCP) for minutes. What a test changes otherwise it restores itself in `finally`.
 */
abstract class LiveTestCase extends TestCase
{
    /** The address list, or the name, of everything the live tests create on the router. */
    protected const TAG = 'lossik-live-test';

    protected const ADDRESS_LIST = '/ip/firewall/address-list';

    /** Seconds; with the last attempt it has to fit into the time limit of a large test. */
    private const WAIT = 60.0;

    /** null = not enabled yet, '' = enabled, otherwise why it failed */
    private static ?string $servicesError = null;

    /** of the certificate `test`, which tools/chr/provision.php creates */
    private static string $fingerprint = '';

    protected Env $env;

    private ?ApiTransport $api = null;

    /** @var list<RestTransport> */
    private array $transports = [];

    /** @var array<string, Query> */
    private array $toCleanUp = [];

    protected function setUp(): void
    {
        $this->env = Env::load();
        if (self::$servicesError === null) {
            // stays when anything below throws: the next tests then fail at once instead of waiting again
            self::$servicesError = 'The REST services of the router were not enabled, see the first failed test';
            $this->enableServices();
            self::$servicesError = '';
        }
        if (self::$servicesError !== '') {
            self::fail(self::$servicesError);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->transports as $transport) {
            $transport->close();
        }
        foreach ($this->toCleanUp as $menu => $items) {
            $this->api()->menu($menu)->delete($items);
        }
        $this->api?->close();
    }

    protected function api(): Client
    {
        if ($this->api === null || !$this->api->isOpen()) {
            $this->api = ApiTransport::connect(
                $this->env->host,
                $this->env->user,
                $this->env->password,
                new ApiOptions(port: $this->env->apiPort, idleTimeout: 20.0),
            );
        }

        return new Client($this->api);
    }

    /**
     * Opens (and closes in tearDown) a REST connection, by default over HTTPS with the certificate of the router
     * pinned.
     */
    protected function rest(
        ?RestOptions $options = null,
        ?string $user = null,
        ?string $password = null,
    ): RestTransport {
        return $this->transports[] = RestTransport::connect(
            $this->env->host,
            $user ?? $this->env->user,
            $password ?? $this->env->password,
            $options ?? $this->https(self::pinned()),
        );
    }

    protected function https(TlsOptions $tls): RestOptions
    {
        return new RestOptions(port: $this->env->httpsPort, tls: $tls);
    }

    protected static function pinned(): TlsOptions
    {
        return TlsOptions::fingerprint(self::$fingerprint);
    }

    /**
     * Called before a test creates items: they are removed after it.
     */
    protected function cleanUpAfter(string $menu, Query $items): void
    {
        $this->toCleanUp[$menu] = $items;
    }

    /**
     * The name of the router, the cheapest proof that a transport works.
     *
     * @return list<array<string, string>>
     */
    protected static function identity(Client $client): array
    {
        return $client->menu('/system/identity')->print();
    }

    /**
     * Sets the certificate of `www-ssl`. The service takes the change over with a delay, so wait after it.
     */
    protected function setCertificate(string $name): void
    {
        $this->setService('www-ssl', ['certificate' => $name]);
    }

    /**
     * @return string|null why a connection with these options is not possible; null = it is
     */
    protected function refusal(TlsOptions $tls): ?string
    {
        try {
            $this->rest($this->https($tls))->close();
        } catch (ConnectionException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Repeats $attempt until it returns null; any other value says what is still missing.
     *
     * @param callable(): ?string $attempt
     */
    protected static function waitUntil(string $state, callable $attempt): void
    {
        $deadline = hrtime(true) / 1e9 + self::WAIT;
        while (($missing = $attempt()) !== null) {
            if (hrtime(true) / 1e9 >= $deadline) {
                self::fail(sprintf('Not reached in %d s: %s; last: %s', self::WAIT, $state, $missing));
            }
            usleep(250_000);
        }
    }

    private function enableServices(): void
    {
        $certificate = $this->api()->menu('/certificate')->first(Query::where('name', 'test'));
        self::$fingerprint = $certificate['fingerprint'] ?? '';
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', self::$fingerprint);

        $this->setService('www', ['disabled' => 'no']);
        $this->setService('www-ssl', ['disabled' => 'no', 'certificate' => 'test']);

        self::waitUntil(
            'REST answers over HTTPS and www answers over HTTP',
            fn (): ?string => $this->refusal(self::pinned()) ?? $this->httpSilence(),
        );
    }

    /**
     * @return string|null why nothing answers over plain HTTP; null = something does. Any HTTP answer will do:
     *                     RouterOS before 7.9 has no REST there
     */
    private function httpSilence(): ?string
    {
        try {
            $this->rest(new RestOptions(https: false, port: $this->env->httpPort))->close();
        } catch (ProtocolException) {
            return null;
        } catch (ConnectionException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * @param array<string, string> $attributes
     */
    private function setService(string $name, array $attributes): void
    {
        $menu = $this->api()->menu('/ip/service');
        foreach ($menu->print(Query::where('name', $name)) as $row) {
            // the dynamic rows are open connections; older versions send no `dynamic`, so it cannot be in the query
            if (($row['dynamic'] ?? 'false') === 'false') {
                $menu->run('set', ['.id' => $row['.id']] + $attributes);

                return;
            }
        }
        self::fail(sprintf('The router has no service %s', $name));
    }
}
