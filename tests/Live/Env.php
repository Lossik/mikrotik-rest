<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use PHPUnit\Framework\AssertionFailedError;

/**
 * The router the live tests run against: the variables tools/chr/run-live.sh exports and the REST ports from
 * phpunit.xml.dist. A missing variable fails the test: a live run that silently tests nothing is worse than a red one.
 */
final readonly class Env
{
    private const PORTS = ['MIKROTIK_LIVE_PORT_API', 'MIKROTIK_LIVE_PORT_HTTP', 'MIKROTIK_LIVE_PORT_HTTPS'];

    private const VARIABLES = [
        'MIKROTIK_LIVE_HOST',
        ...self::PORTS,
        'MIKROTIK_LIVE_USER',
        'MIKROTIK_LIVE_PASS',
        'CHR_VERSION',
    ];

    private function __construct(
        public string $host,
        public int $apiPort,
        public int $httpPort,
        public int $httpsPort,
        public string $user,
        public string $password,
        public string $chrVersion,
    ) {
    }

    /**
     * @throws AssertionFailedError a variable is missing, empty or (a port) not a number
     */
    public static function load(): self
    {
        $values = [];
        foreach (self::VARIABLES as $name) {
            $values[$name] = (string) getenv($name);
        }
        $missing = array_keys($values, '', true);
        if ($missing !== []) {
            throw new AssertionFailedError(
                'The live tests need the environment variables set by tools/chr/run-live.sh; missing: '
                . implode(', ', $missing),
            );
        }
        foreach (self::PORTS as $name) {
            if (!ctype_digit($values[$name])) {
                throw new AssertionFailedError(sprintf('%s is not a port number: %s', $name, $values[$name]));
            }
        }

        return new self(
            $values['MIKROTIK_LIVE_HOST'],
            (int) $values['MIKROTIK_LIVE_PORT_API'],
            (int) $values['MIKROTIK_LIVE_PORT_HTTP'],
            (int) $values['MIKROTIK_LIVE_PORT_HTTPS'],
            $values['MIKROTIK_LIVE_USER'],
            $values['MIKROTIK_LIVE_PASS'],
            $values['CHR_VERSION'],
        );
    }
}
