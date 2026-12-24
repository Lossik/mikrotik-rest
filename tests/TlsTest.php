<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests;

use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\Mikrotik\Rest\Tests\Support\FakeRouter;
use Lossik\Mikrotik\Rest\TlsOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * RestTransport over HTTPS: which routers each of the TlsOptions accepts.
 *
 * The self-signed certificates are generated for the run: A, B and C for 127.0.0.1 and ::1, `renewed A` with the key
 * of A, and `other name`. The CA directories hold certificates under their hashed names, see setUpBeforeClass().
 */
#[Medium]
final class TlsTest extends TestCase
{
    /** The server without a certificate, see startRouter() */
    private const NO_CERTIFICATE = 'none';

    /** RFC 7919 ffdhe2048 (public parameters, not a key) */
    private const DH_PARAMETERS = <<<'PEM'
        -----BEGIN DH PARAMETERS-----
        MIIBCAKCAQEA//////////+t+FRYortKmq/cViAnPTzx2LnFg84tNpWp4TZBFGQz
        +8yTnc4kmz75fS/jY2MMddj2gbICrsRhetPfHtXV/WVhJDP1H18GbtCFY2VVPe0a
        87VXE15/V8k1mE8McODmi3fipona8+/och3xWKE2rec1MKzKT0g6eXq8CrGCsyT7
        YdEIqUuyyOP7uWrat2DX9GgdT0Kj3jlN9K5W7edjcrsZCwenyO4KbXCeAvzhzffi
        7MA0BM0oNC9hkXL+nOmFg/+OTxIy7vKBg8P+OxtMb61zO7X8vC7CIAXFjvGDfRaD
        ssbzSibBsu/6iGtCOGEoXJf//////////wIBAg==
        -----END DH PARAMETERS-----

        PEM;

    /** A CRL of a throwaway CA (public data); PHP cannot create one */
    private const CRL = <<<'PEM'
        -----BEGIN X509 CRL-----
        MIIBZDBOMA0GCSqGSIb3DQEBCwUAMB8xHTAbBgNVBAMMFHRocm93YXdheSBDUkwg
        aXNzdWVyFw0yNjEyMjQxNTQ1NDNaFw0zNjEyMjExNTQ1NDNaMA0GCSqGSIb3DQEB
        CwUAA4IBAQA8AUQamlQ7zZcy0OvELs72pD9FTJAEvTGC9ezIbwTSAtR9JyooNVgt
        lHnUSbx5akOmoh6Q7yD8eQClMQfQurmKQm3BM2gFwe76hA6Uja0ezixeiMvKLthD
        JvkO/iml6F+PVLKkN4bndcXUj4MaTnK3SbrTD12kxV+I5aMj1sTI/e6X35hPtB6P
        /g4BtDvaboj+3folrtAgzP+hTb6L3fq8l7Nb/RMIwbx4IFGLzQehE2pUSOiAR5GS
        QeiHlEbNml/FopKcuaCa2n1BxD1oplpgg7yPW2ono4QLq5MGNVq6lmnmA5lz1nGA
        saubfrR2yvQNgbJM+v64c7majWWu4q0x
        -----END X509 CRL-----

        PEM;

    private static string $dir;

    /** @var array<string, string> the SHA-256 fingerprints */
    private static array $fingerprints = [];

    public static function setUpBeforeClass(): void
    {
        self::$dir = str_replace('\\', '/', sys_get_temp_dir()) . '/mikrotik-rest-tls-' . bin2hex(random_bytes(6));
        mkdir(self::$dir, 0700);
        file_put_contents(self::$dir . '/dh.pem', self::DH_PARAMETERS);
        $names = 'IP:127.0.0.1,IP:::1';
        $key = self::createCertificate('A', $names);
        self::createCertificate('renewed A', $names, $key);
        self::createCertificate('B', $names);
        self::createCertificate('C', $names);
        self::createCertificate('other name', 'DNS:router.example.com');
        self::createCaDirectory('dir A', 'A');
        self::createCaDirectory('dir A+B', 'A', 'B');
        self::createCaDirectory('dir C', 'C');
        self::createCaDirectory('dir empty');
        // a certificate under a name OpenSSL does not look up
        copy(self::$dir . '/A.crt', self::$dir . '/dir empty/A.crt');
        // a name that OpenSSL would take for two directories
        copy(self::$dir . '/A.crt', self::$dir . '/A' . PATH_SEPARATOR . 'copy.crt');
        // all sort before the certificate and are not one: as a link that points nowhere, a file left empty and a
        // broken one
        mkdir(self::$dir . '/dir A/00000000.0');
        touch(self::$dir . '/dir A/00000000.1');
        file_put_contents(
            self::$dir . '/dir A/00000000.2',
            "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
        );
        // a certificate followed by a broken one: cURL fails on the whole file
        file_put_contents(
            self::$dir . '/dir A/00000000.3',
            file_get_contents(self::$dir . '/B.crt') . "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
        );
        // two certificates in one file, which cURL loads
        self::createCaDirectory('dir bundle', 'B');
        $bundle = (string) (glob(self::$dir . '/dir bundle/*.0') ?: [])[0];
        file_put_contents($bundle, file_get_contents(self::$dir . '/A.crt'), FILE_APPEND);
        // one directory, although OpenSSL would take its name for two
        self::createCaDirectory('dir C' . PATH_SEPARATOR . 'dir A', 'C');
        // what cURL loads although not every PEM block of the file is a certificate
        self::createCaDirectory('dir crl', 'A');
        file_put_contents((string) (glob(self::$dir . '/dir crl/*.0') ?: [])[0], self::CRL, FILE_APPEND);
        self::createCaDirectory('dir key', 'A');
        copy(self::$dir . '/A.pem', (string) (glob(self::$dir . '/dir key/*.0') ?: [])[0]);
        self::createCaDirectory('dir text', 'A');
        file_put_contents(
            (string) (glob(self::$dir . '/dir text/*.0') ?: [])[0],
            "See -----BEGIN CERTIFICATE----- in the manual.\n",
            FILE_APPEND,
        );
        // the form of "openssl x509 -trustout", which OpenSSL loads too
        self::createCaDirectory('dir trusted', 'A');
        $trusted = (string) (glob(self::$dir . '/dir trusted/*.0') ?: [])[0];
        $pem = (string) file_get_contents($trusted);
        file_put_contents($trusted, str_replace(' CERTIFICATE-----', ' TRUSTED CERTIFICATE-----', $pem));
    }

    public static function tearDownAfterClass(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::$dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir(self::$dir);
    }

    /**
     * TLS options as [cafile, capath], a fingerprint or the options themselves => certificate of the router.
     *
     * @return iterable<string, array{array{string|null, string|null}|string|TlsOptions, string, 2?: string}>
     */
    public static function trustedRouters(): iterable
    {
        yield 'CA file' => [['A', null], 'A'];
        yield 'CA directory' => [[null, 'dir A'], 'A'];
        yield 'CA directory with a certificate in the trusted form' => [[null, 'dir trusted'], 'A'];
        yield 'CA directory with two certificates in one file' => [[null, 'dir bundle'], 'A'];
        yield 'CA directory, a CRL after the certificate' => [[null, 'dir crl'], 'A'];
        yield 'CA directory, the key after the certificate' => [[null, 'dir key'], 'A'];
        yield 'CA directory, text naming a PEM block after the certificate' => [[null, 'dir text'], 'A'];
        yield 'CA directory with two certificates, one of them' => [[null, 'dir A+B'], 'A'];
        yield 'CA directory with two certificates, the other one' => [[null, 'dir A+B'], 'B'];
        yield 'CA file and directory, certificate in the file' => [['A', 'dir C'], 'A'];
        yield 'CA file and directory, certificate in the directory' => [['C', 'dir A'], 'A'];
        yield 'CA file and a directory without certificates' => [['A', 'dir empty'], 'A'];
        // refused without a directory, see testCaFileNamedLikeAListOfDirectoriesIsRefusedWithoutADirectory()
        yield 'CA file named like a list, with a directory' => [['A' . PATH_SEPARATOR . 'copy', 'dir C'], 'A'];
        yield 'fingerprint' => ['other name', 'other name'];
        yield 'fingerprint in upper case' => ['OTHER NAME', 'other name'];
        yield 'fingerprint, IPv6 host' => ['A', 'A', '::1'];
        yield 'unverified' => [TlsOptions::unverified(), 'other name'];
        yield 'unverified, router without a certificate' => [TlsOptions::unverified(), self::NO_CERTIFICATE];
    }

    /**
     * @param array{string|null, string|null}|string|TlsOptions $tls
     */
    #[DataProvider('trustedRouters')]
    public function testTrustedRouterIsAccepted(
        array|string|TlsOptions $tls,
        string $certificate,
        string $host = '127.0.0.1',
    ): void {
        if ($host === '::1' && @stream_socket_server('tcp://[::1]:0') === false) {
            self::markTestSkipped('No IPv6 loopback on this machine');
        }
        $router = self::startRouter([$certificate], $host === '::1' ? '[::1]' : $host);

        $transport = $router->connect($host, https: true, tls: self::tls($tls));

        self::assertTrue($transport->isOpen());
        self::assertCount(1, $router->requests());
    }

    /**
     * TLS options as in trustedRouters() => certificates of the router, one for each connection.
     *
     * @return iterable<string, array{array{string|null, string|null}|string|TlsOptions|null, list<string>}>
     */
    public static function untrustedRouters(): iterable
    {
        yield 'no TLS options' => [null, ['A']];
        yield 'CA certificates of the system' => [[null, null], ['A']];
        yield 'another CA file' => [['C', null], ['A']];
        yield 'another CA directory' => [[null, 'dir C'], ['A']];
        yield 'another CA file and directory' => [['C', 'dir C'], ['A']];
        yield 'CA directory without a hashed certificate' => [[null, 'dir empty'], ['A']];
        yield 'CA directory that does not exist' => [[null, 'dir missing'], ['A']];
        yield 'empty CA file name' => [TlsOptions::verified(cafile: ''), ['A']];
        yield 'empty CA directory name' => [TlsOptions::verified(capath: ''), ['A']];
        yield 'certificate for another name' => [['other name', null], ['other name']];
        yield 'verified, router without a certificate' => [['A', null], [self::NO_CERTIFICATE]];
        yield 'another fingerprint' => ['B', ['A']];
        yield 'empty fingerprint' => [TlsOptions::fingerprint(''), ['A']];
        yield 'fingerprint, router without a certificate' => ['A', [self::NO_CERTIFICATE]];
        yield 'fingerprint, another key right after it was checked' => ['A', ['A', 'B']];
    }

    /**
     * @param array{string|null, string|null}|string|TlsOptions|null $tls
     * @param non-empty-list<string> $certificates
     */
    #[DataProvider('untrustedRouters')]
    public function testUntrustedRouterGetsNoRequest(array|string|TlsOptions|null $tls, array $certificates): void
    {
        $router = self::startRouter($certificates);

        try {
            $router->connect(https: true, tls: $tls === null ? null : self::tls($tls));
            self::fail('connect() succeeded');
        } catch (ConnectionException $e) {
            self::assertSame(ConnectionException::class, $e::class);
        }

        self::assertSame([], $router->requests());
    }

    public function testCaFileNamedLikeAListOfDirectoriesIsRefusedWithoutADirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TlsOptions::verified(cafile: self::$dir . '/A' . PATH_SEPARATOR . 'copy.crt');
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function cafilesBesideADirectoryNamedLikeAList(): iterable
    {
        yield 'without a CA file' => [null];
        yield 'with a CA file' => ['A'];
    }

    #[DataProvider('cafilesBesideADirectoryNamedLikeAList')]
    public function testCaDirectoryNamedLikeAListOfDirectoriesIsRefused(?string $cafile): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TlsOptions::verified(
            $cafile === null ? null : self::$dir . "/$cafile.crt",
            self::$dir . '/dir C' . PATH_SEPARATOR . 'dir A',
        );
    }

    public function testNothingListeningIsAConnectionErrorWithAFingerprint(): void
    {
        $router = self::startRouter(['A']);
        $router->stop();

        try {
            $router->connect(https: true, tls: self::tls('A'));
            self::fail('connect() succeeded');
        } catch (ConnectionException $e) {
            self::assertSame(ConnectionException::class, $e::class);
        }
    }

    public function testAnotherKeyIsRefusedOnANewConnectionAfterTheFingerprintWasChecked(): void
    {
        // the connections: the check of the fingerprint, the login, the command
        $router = self::startRouter(['A', 'A', 'B']);
        $transport = $router->connect(https: true, tls: self::tls('A'));

        try {
            $transport->execute(new Command('/x', 'add'));
            self::fail('The command succeeded');
        } catch (ConnectionException $e) {
            self::assertSame(ConnectionException::class, $e::class);
        }

        self::assertFalse($transport->isOpen());
        self::assertSame([], $router->commands());
    }

    public function testCertificateRenewedWithTheSameKeyIsAcceptedAfterTheFingerprintWasChecked(): void
    {
        $router = self::startRouter(['A', 'A', 'renewed A']);
        $transport = $router->connect(https: true, tls: self::tls('A'));

        $transport->execute(new Command('/x', 'add'));

        self::assertSame([3], array_column($router->commands(), 'connection'));
    }

    /**
     * @return iterable<string, array{string|null, string, int}>
     */
    public static function caDirectoriesBesideTheDefaultBundle(): iterable
    {
        yield 'no directory, the bundle is trusted' => [null, 'connected', 1];
        yield 'directory with another certificate' => ['dir C', ConnectionException::class, 0];
        yield 'directory without a hashed certificate' => ['dir empty', ConnectionException::class, 0];
    }

    #[DataProvider('caDirectoriesBesideTheDefaultBundle')]
    public function testDefaultBundleIsNotTrustedWhenACaDirectoryIsGiven(
        ?string $capath,
        string $outcome,
        int $requests,
    ): void {
        $router = self::startRouter(['A']);

        $process = proc_open([
            PHP_BINARY,
            // PHP prefers this one to curl.cainfo
            '-d', 'openssl.cafile=',
            '-d', 'curl.cainfo=' . self::$dir . '/A.crt',
            __DIR__ . '/Support/connect-tls.php',
            (string) $router->port,
            ...($capath === null ? [] : [self::$dir . '/' . $capath]),
        ], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        proc_close($process);

        self::assertSame($outcome, $output);
        self::assertCount($requests, $router->requests());
    }

    /**
     * @param array{string|null, string|null}|string|TlsOptions $tls
     */
    private static function tls(array|string|TlsOptions $tls): TlsOptions
    {
        if ($tls instanceof TlsOptions) {
            return $tls;
        }
        if (is_array($tls)) {
            [$cafile, $capath] = $tls;

            return TlsOptions::verified(
                $cafile === null ? null : self::$dir . "/$cafile.crt",
                $capath === null ? null : self::$dir . "/$capath",
            );
        }

        return TlsOptions::fingerprint(
            self::$fingerprints[$tls] ?? strtoupper(self::$fingerprints[strtolower($tls)]),
        );
    }

    /**
     * @param non-empty-list<string> $certificates
     */
    private static function startRouter(array $certificates, string $address = '127.0.0.1'): FakeRouter
    {
        return $certificates === [self::NO_CERTIFICATE]
            ? FakeRouter::startAnonymousTls(self::$dir . '/dh.pem')
            : FakeRouter::startTls(
                array_map(static fn (string $name): string => self::$dir . "/$name.pem", $certificates),
                $address,
            );
    }

    /**
     * Writes `<name>.crt` with the certificate and `<name>.pem` with its key too.
     *
     * @param string $names the subjectAltName extension
     * @param \OpenSSLAsymmetricKey|null $key null = a new one
     */
    private static function createCertificate(
        string $name,
        string $names,
        ?\OpenSSLAsymmetricKey $key = null,
    ): \OpenSSLAsymmetricKey {
        $config = self::$dir . '/openssl.cnf';
        file_put_contents($config, <<<INI
            [req]
            distinguished_name = dn
            [dn]
            [extensions]
            subjectAltName = $names
            basicConstraints = critical,CA:TRUE

            INI);
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'extensions'];
        $key ??= openssl_pkey_new([
            'config' => $config,
            // not used for this type of key, but PHP refuses to go on without it
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $csrKey = $key; // passed by reference
        $csr = openssl_csr_new(['commonName' => $name], $csrKey, $options);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = openssl_csr_sign($csr, null, $key, 2, $options, random_int(1, PHP_INT_MAX));
        self::assertInstanceOf(\OpenSSLCertificate::class, $certificate);
        openssl_x509_export_to_file($certificate, self::$dir . "/$name.crt");
        openssl_pkey_export($key, $keyPem, null, $options);
        self::assertIsString($keyPem);
        file_put_contents(self::$dir . "/$name.pem", file_get_contents(self::$dir . "/$name.crt") . $keyPem);
        self::$fingerprints[$name] = (string) openssl_x509_fingerprint($certificate, 'sha256');

        return $key;
    }

    private static function createCaDirectory(string $directory, string ...$certificates): void
    {
        mkdir(self::$dir . "/$directory");
        foreach ($certificates as $name) {
            $pem = (string) file_get_contents(self::$dir . "/$name.crt");
            $hash = openssl_x509_parse($pem)['hash'] ?? null;
            self::assertIsString($hash);
            file_put_contents(self::$dir . "/$directory/$hash.0", $pem);
        }
    }
}
