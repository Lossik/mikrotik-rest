<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest;

/**
 * Connection options of RestTransport. All times are in seconds.
 */
final readonly class RestOptions
{
    public const HTTPS_PORT = 443;

    public const HTTP_PORT = 80;

    /**
     * cURL takes 0 milliseconds as "no limit" and both limits added up have to fit into 32 bits, hence the range.
     */
    private const MIN_TIMEOUT = 0.001;

    private const MAX_TIMEOUT = 1_000_000.0;

    /**
     * @param bool $https false = plain HTTP, which sends the password in every request in clear (RouterOS 7.9+)
     * @param int|null $port null = 443 with HTTPS and 80 without (see effectivePort())
     * @param float $connectTimeout the limit for opening a connection, the TLS handshake included; with
     *                              TlsOptions::fingerprint() RestTransport::connect() opens two in a row
     * @param float $responseTimeout the limit for a response. cURL counts its limit from the start of the request, so
     *                               a response may take up to connectTimeout longer. RouterOS itself ends a command
     *                               after about 60 s; keep this above it, otherwise its answer is thrown away while
     *                               the command keeps running on the router
     * @param TlsOptions|null $tls null = TlsOptions::verified(); only with HTTPS
     * @throws \InvalidArgumentException a port outside 1-65535, a limit outside 0.001-1000000 s, $tls without HTTPS
     */
    public function __construct(
        public bool $https = true,
        public ?int $port = null,
        public float $connectTimeout = 10.0,
        public float $responseTimeout = 75.0,
        public ?TlsOptions $tls = null,
    ) {
        if ($tls !== null && !$https) {
            throw new \InvalidArgumentException('The option tls needs HTTPS');
        }
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new \InvalidArgumentException(sprintf('The port %d is not between 1 and 65535', $port));
        }
        foreach (['connectTimeout' => $connectTimeout, 'responseTimeout' => $responseTimeout] as $name => $seconds) {
            // written this way round so that NAN is refused too
            if (!($seconds >= self::MIN_TIMEOUT && $seconds <= self::MAX_TIMEOUT)) {
                throw new \InvalidArgumentException(sprintf(
                    '%s must be between %s and %d seconds, %s given',
                    $name,
                    self::MIN_TIMEOUT,
                    self::MAX_TIMEOUT,
                    var_export($seconds, true),
                ));
            }
        }
    }

    /**
     * The port to connect to: the one set, otherwise 443 with HTTPS and 80 without.
     */
    public function effectivePort(): int
    {
        return $this->port ?? ($this->https ? self::HTTPS_PORT : self::HTTP_PORT);
    }
}
