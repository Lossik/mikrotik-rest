<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests;

use Lossik\Mikrotik\Rest\RestOptions;
use Lossik\Mikrotik\Rest\TlsOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type Arguments array{
 *     https?: bool,
 *     port?: int,
 *     connectTimeout?: float,
 *     responseTimeout?: float,
 *     tls?: TlsOptions,
 * }
 */
final class RestOptionsTest extends TestCase
{
    /**
     * @return iterable<string, array{RestOptions, int}>
     */
    public static function ports(): iterable
    {
        yield 'HTTPS by default' => [new RestOptions(), 443];
        yield 'plain HTTP' => [new RestOptions(https: false), 80];
        yield 'the port set, lowest' => [new RestOptions(port: 1), 1];
        yield 'the port set, highest' => [new RestOptions(https: false, port: 65535), 65535];
    }

    #[DataProvider('ports')]
    public function testEffectivePort(RestOptions $options, int $port): void
    {
        self::assertSame($port, $options->effectivePort());
    }

    /**
     * @return iterable<string, array{Arguments}>
     */
    public static function refused(): iterable
    {
        yield 'port 0' => [['port' => 0]];
        yield 'port above 65535' => [['port' => 70000]];
        yield 'tls without HTTPS' => [['https' => false, 'tls' => TlsOptions::verified()]];
        foreach (['connectTimeout', 'responseTimeout'] as $name) {
            yield "$name 0 (cURL: no limit)" => [[$name => 0.0]];
            yield "$name below a millisecond" => [[$name => 0.0001]];
            yield "$name above the maximum" => [[$name => 1_000_001.0]];
            yield "$name INF" => [[$name => INF]];
            yield "$name NAN" => [[$name => NAN]];
        }
    }

    /**
     * @param Arguments $arguments
     */
    #[DataProvider('refused')]
    public function testValueOutOfRangeIsRefused(array $arguments): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RestOptions(...$arguments);
    }

    public function testLimitsAtTheEndsOfTheRangeAreAccepted(): void
    {
        $options = new RestOptions(connectTimeout: 0.001, responseTimeout: 1_000_000.0);

        self::assertSame(0.001, $options->connectTimeout);
        self::assertSame(1_000_000.0, $options->responseTimeout);
    }
}
