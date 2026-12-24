<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\Mikrotik\Rest\TlsOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * The service `www-ssl` with a self-signed certificate and with none.
 */
#[Group('live')]
#[Large]
final class TlsLiveTest extends LiveTestCase
{
    public function testFingerprintShownByTheRouterIsAccepted(): void
    {
        $client = new Client($this->rest($this->https(self::pinned())));

        self::assertSame(self::identity($this->api()), self::identity($client));
    }

    /**
     * @return iterable<string, array{TlsOptions}>
     */
    public static function refusingOptions(): iterable
    {
        yield 'a foreign fingerprint' => [TlsOptions::fingerprint(hash('sha256', 'not the router'))];
        yield 'a self-signed certificate' => [TlsOptions::verified()];
    }

    #[DataProvider('refusingOptions')]
    public function testCertificateIsRefused(TlsOptions $tls): void
    {
        $this->assertRefused($tls);
    }

    public function testWithoutACertificateOnlyUnverifiedConnects(): void
    {
        try {
            $this->setCertificate('none');
            // unverified() alone would not do: it connects with the certificate still there too
            self::waitUntil(
                'www-ssl serves without a certificate',
                fn (): ?string => $this->refusal(self::pinned()) === null
                    ? 'the certificate is still served'
                    : $this->refusal(TlsOptions::unverified()),
            );

            $client = new Client($this->rest($this->https(TlsOptions::unverified())));
            self::assertSame(self::identity($this->api()), self::identity($client));
            $this->assertRefused(self::pinned());
            $this->assertRefused(TlsOptions::verified());
        } finally {
            $this->setCertificate('test');
            self::waitUntil(
                'www-ssl serves the certificate again',
                fn (): ?string => $this->refusal(self::pinned()),
            );
        }
    }

    /**
     * Not by a time limit and not by an answer of the router: those are subclasses of ConnectionException.
     */
    private function assertRefused(TlsOptions $tls): void
    {
        try {
            $this->rest($this->https($tls));
        } catch (ConnectionException $e) {
            self::assertSame(ConnectionException::class, $e::class, $e->getMessage());

            return;
        }
        self::fail('The TLS connection was accepted');
    }
}
