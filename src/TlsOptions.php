<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest;

use Lossik\DeviceCommunication\ConnectionException;

/**
 * How RestTransport authenticates the router with HTTPS.
 *
 *     new RestOptions(tls: TlsOptions::verified(cafile: '/etc/ssl/router-ca.pem'))
 *     new RestOptions(tls: TlsOptions::fingerprint('5f3c…'))   // a self-signed router certificate, pinned
 *     new RestOptions(tls: TlsOptions::unverified())           // DANGEROUS: encrypted, router not authenticated
 */
final readonly class TlsOptions
{
    private const NOT_VERIFIED = [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];

    /**
     * @param array<int, mixed> $curl
     * @param string|null $sha256 the fingerprint the certificate must have
     */
    private function __construct(
        private array $curl,
        private ?string $cafile = null,
        private ?string $capath = null,
        /** @internal used by RestTransport */
        public ?string $sha256 = null,
    ) {
    }

    /**
     * The certificate chain and the host name are verified (the default). When $cafile or $capath is given, only the
     * certificates in them are trusted, not those of the system.
     *
     * @param string|null $cafile a PEM file of trusted certificates; null (with $capath null) = what cURL uses in PHP
     *                            (openssl.cafile or curl.cainfo of php.ini, otherwise its default)
     * @param string|null $capath a directory of trusted certificates (hashed names, see `openssl rehash`)
     * @throws \InvalidArgumentException the name of $cafile holds PATH_SEPARATOR and there is no $capath, or $capath is
     *                                   a directory whose name holds it
     */
    public static function verified(?string $cafile = null, ?string $capath = null): self
    {
        // curlOptions() then gives cURL the file as the CA directory too, and OpenSSL splits that one on
        // PATH_SEPARATOR into directories it would trust; an empty value is no way out, cURL refuses it on Linux
        if ($capath === null && $cafile !== null && str_contains($cafile, PATH_SEPARATOR)) {
            throw new \InvalidArgumentException(sprintf(
                'The name of the CA file must not hold "%s" (cURL would read it as a list of directories): %s',
                PATH_SEPARATOR,
                $cafile,
            ));
        }

        // the same for the directory: cURL would trust the directories its name splits into instead of it
        if ($capath !== null && str_contains($capath, PATH_SEPARATOR) && @is_dir($capath)) {
            throw new \InvalidArgumentException(sprintf(
                'The name of the CA directory must not hold "%s" (cURL would read it as a list of directories): %s',
                PATH_SEPARATOR,
                $capath,
            ));
        }

        return new self([CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2], $cafile, $capath);
    }

    /**
     * Only the certificate with this SHA-256 fingerprint is accepted (pinning; meant for the self-signed certificate
     * of a router). The chain and the host name are not verified.
     *
     * RestTransport::connect() checks the fingerprint on a connection of its own, before the password is sent. From
     * then on the transport checks the public key: a certificate renewed with the same key is accepted until the next
     * connect().
     *
     * @param string $sha256 64 hex digits, as `/certificate print` of RouterOS shows them
     */
    public static function fingerprint(string $sha256): self
    {
        return new self(self::NOT_VERIFIED, sha256: $sha256);
    }

    /**
     * DANGEROUS: verifies nothing. The connection is encrypted but the router is NOT authenticated - anyone in the
     * path can impersonate it and read the password. Use verified() or fingerprint() unless nothing else works.
     *
     * Offers also anonymous Diffie-Hellman, the only thing `www-ssl` uses when no certificate is set on the router.
     * TLS is limited to 1.2, because TLS 1.3 has no anonymous ciphers.
     */
    public static function unverified(): self
    {
        return new self(self::NOT_VERIFIED + [
            // OpenSSL allows anonymous ciphers only at security level 0
            CURLOPT_SSL_CIPHER_LIST => 'ADH:ALL:@SECLEVEL=0',
            CURLOPT_SSLVERSION => CURL_SSLVERSION_MAX_TLSv1_2,
        ]);
    }

    /**
     * @internal used by RestTransport
     * @return array<int, mixed>
     * @throws ConnectionException $capath holds no certificate
     */
    public function curlOptions(): array
    {
        if ($this->cafile === null && $this->capath === null) {
            return $this->curl;
        }

        // cURL adds its default CA file or directory to the one that is set, so both have to be set, always to
        // something the caller trusts: a file given as the directory adds nothing, and an empty value is an error
        return $this->curl + [
            CURLOPT_CAINFO => $this->cafile ?? self::firstCertificate((string) $this->capath),
            CURLOPT_CAPATH => $this->capath ?? $this->cafile,
        ];
    }

    /**
     * @throws ConnectionException
     */
    private static function firstCertificate(string $capath): string
    {
        foreach (is_dir($capath) ? (array) @scandir($capath) : [] as $name) {
            $file = $capath . '/' . $name;
            // the names by which OpenSSL looks certificates up; not an empty, broken or unreadable file, nor a link
            // left behind by a deleted certificate
            if (preg_match('/^[0-9a-f]{8}\.\d+$/D', (string) $name) === 1 && self::isCertificateFile($file)) {
                return $file;
            }
        }
        throw new ConnectionException(
            sprintf('No certificate to trust in %s (hashed names expected, see openssl rehash)', $capath),
        );
    }

    /**
     * Holds a certificate and every certificate block of it is readable: cURL loads the whole file and fails on a
     * broken one, while openssl_x509_read() reads only the first one, and does not know the TRUSTED form. A block
     * starts a line; blocks of other kinds (a CRL, a key, DH parameters) are loaded or passed over, not checked here.
     */
    private static function isCertificateFile(string $file): bool
    {
        $pem = str_replace('TRUSTED CERTIFICATE', 'CERTIFICATE', (string) @file_get_contents($file));
        preg_match_all('/^-----BEGIN (?:X509 )?CERTIFICATE-----/m', $pem, $blocks, PREG_OFFSET_CAPTURE);
        foreach ($blocks[0] as [, $offset]) {
            if (@openssl_x509_read(substr($pem, $offset)) === false) {
                return false;
            }
        }

        return $blocks[0] !== [];
    }
}
