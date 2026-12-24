<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest;

use Lossik\DeviceCommunication\AuthenticationException;
use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\CommunicationException;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\QueryWords;
use Lossik\DeviceCommunication\Result;
use Lossik\DeviceCommunication\TimeoutException;
use Lossik\DeviceCommunication\Transport;
use Lossik\DeviceCommunication\TrapException;
use Lossik\DeviceCommunication\UnsupportedOperationException;

/**
 * The RouterOS REST API (RouterOS 7.1 and newer) as a Transport.
 *
 *     $transport = RestTransport::connect('router.example.com', 'admin', 'secret');
 *
 * Every command is one `POST /rest/<menu>/<verb>`. Values are passed as bytes, unchanged in both directions. Nothing is
 * ever repeated by the library: after a TimeoutException or a ConnectionException a change may have been made on the
 * router. Any ConnectionException closes the transport; every further call then throws ConnectionException without I/O.
 */
final class RestTransport implements Transport
{
    /** ETIMEDOUT on Linux, macOS and Windows */
    private const TIMEOUT_ERRNOS = [110, 60, 10060];

    /**
     * @param \CurlHandle|null $curl null = closed
     * @param string $baseUrl 'https://host:port'
     */
    private function __construct(private ?\CurlHandle $curl, private readonly string $baseUrl)
    {
    }

    /**
     * Verifies the login with one `/system/identity/print`, so the user needs the policies `read`, `api` and
     * `rest-api`. With HTTPS the router is authenticated as RestOptions::$tls says, by default its certificate and
     * host name are verified against the CA certificates cURL uses (see TlsOptions::verified()).
     *
     * @param string $host a host name, an IPv4 address or an IPv6 address (with or without brackets), without a port
     * @throws \InvalidArgumentException the host is none of these, the user name contains `:` or NUL, the password
     *                                   contains NUL (nothing was sent)
     * @throws AuthenticationException the router refused the login (HTTP 401)
     * @throws TrapException the router refused the verifying command (e.g. a missing policy)
     * @throws TimeoutException 'connectTimeout' or 'responseTimeout'
     * @throws ProtocolException the answer does not come from the REST API
     * @throws ConnectionException the router is unreachable, or the TLS handshake failed (e.g. its certificate is not
     *                             trusted; the password was not sent)
     * @throws CommunicationException
     */
    public static function connect(
        string $host,
        string $user,
        #[\SensitiveParameter] string $password,
        RestOptions $options = new RestOptions(),
    ): self {
        // Basic authentication ends the user name at the first colon
        if (strpbrk($user, ":\x00") !== false) {
            throw new \InvalidArgumentException('The user name must not contain a colon or a NUL byte');
        }
        if (str_contains($password, "\x00")) {
            throw new \InvalidArgumentException('The password must not contain a NUL byte');
        }
        $address = self::urlHost($host) . ':' . $options->effectivePort();
        $connectTimeout = (int) ceil($options->connectTimeout * 1000);
        $curl = curl_init();
        if ($curl === false) {
            throw new ConnectionException('Cannot initialise cURL');
        }
        $transport = new self($curl, ($options->https ? 'https://' : 'http://') . $address);
        $transport->setOptions([
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:'],
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERNAME => $user,
            CURLOPT_PASSWORD => $password,
            // not even a proxy from the environment may see the password
            CURLOPT_PROXY => '',
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_MAXCONNECTS => 1,
            // without it limits below one second may expire at once
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeout,
            // cURL counts this limit from the start of the request, connecting included
            CURLOPT_TIMEOUT_MS => $connectTimeout + (int) ceil($options->responseTimeout * 1000),
        ]);
        if ($options->https) {
            $tls = $options->tls ?? TlsOptions::verified();
            $transport->setOptions($tls->curlOptions());
            if ($tls->sha256 !== null) {
                $transport->setOptions([
                    CURLOPT_PINNEDPUBLICKEY => self::publicKeyPin($address, $tls->sha256, $options->connectTimeout),
                ]);
            }
        }
        $transport->execute(new Command('/system/identity', 'print'));

        return $transport;
    }

    /**
     * @throws TrapException the router refused the command (the transport stays open)
     * @throws AuthenticationException HTTP 401 (the transport stays open)
     * @throws ConnectionException the transport is closed, or got closed by this call (a time limit, a lost connection,
     *                             an unexpected response)
     * @throws UnsupportedOperationException a query with another verb than `print`, or a query key that would read as
     *                                       another query word (nothing was sent)
     */
    public function execute(Command $command): Result
    {
        if ($this->curl === null) {
            throw new ConnectionException('The transport is closed');
        }
        $body = self::requestBody($command);
        $this->setOptions([
            CURLOPT_URL => $this->baseUrl . '/rest' . self::path($command),
            CURLOPT_POSTFIELDS => $body,
            // cURL repeats a request when a reused connection turns out to be closed; a change must not run twice
            CURLOPT_FRESH_CONNECT => $command->verb !== 'print',
        ]);
        $response = curl_exec($this->curl);
        if (!is_string($response)) {
            $errno = curl_errno($this->curl);
            $message = sprintf('%s: %s (cURL error %d)', $this->baseUrl, curl_error($this->curl), $errno);
            // 0 = the request was not started yet; the limit for the whole request is always longer than that for
            // connecting, so before this point only the latter can run out
            $connecting = curl_getinfo($this->curl, CURLINFO_PRETRANSFER_TIME_T) === 0;
            $this->close();
            throw $errno === CURLE_OPERATION_TIMEDOUT
                ? new TimeoutException($message, $connecting ? 'connectTimeout' : 'responseTimeout')
                : new ConnectionException($message);
        }
        $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        try {
            return self::result($status, $response);
        } catch (ConnectionException $e) {
            $this->close();
            throw $e;
        }
    }

    public function close(): void
    {
        $this->curl = null;
    }

    public function isOpen(): bool
    {
        return $this->curl !== null;
    }

    /**
     * A refused option must not lead to a request without it (e.g. without a time limit).
     *
     * @param array<int, mixed> $options
     * @throws ConnectionException
     */
    private function setOptions(#[\SensitiveParameter] array $options): void
    {
        if ($this->curl === null || !curl_setopt_array($this->curl, $options)) {
            $this->close();
            throw new ConnectionException('cURL refused an option of the request');
        }
    }

    /**
     * Checks the fingerprint of the certificate on a connection of its own, because cURL can check only the public key.
     *
     * @return string the pin of its public key for cURL
     * @throws ConnectionException
     */
    private static function publicKeyPin(string $address, string $sha256, float $connectTimeout): string
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'peer_fingerprint' => ['sha256' => $sha256],
            'capture_peer_cert' => true,
        ]]);
        $started = hrtime(true);
        // a failed TLS handshake leaves errno 0 and no errstr; its reason is only in the warnings
        $warnings = [];
        set_error_handler(static function (int $level, string $warning) use (&$warnings): bool {
            $warnings[] = $warning;

            return true;
        }, E_WARNING);
        try {
            $stream = stream_socket_client(
                'ssl://' . $address,
                $errno,
                $errstr,
                $connectTimeout,
                STREAM_CLIENT_CONNECT,
                $context,
            );
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            $message = sprintf('Cannot connect to ssl://%s: %s', $address, implode('; ', $warnings));
            $timedOut = in_array($errno, self::TIMEOUT_ERRNOS, true)
                || ($errno === 0 && (hrtime(true) - $started) / 1e9 >= $connectTimeout);
            throw $timedOut
                ? new TimeoutException($message, 'connectTimeout')
                : new ConnectionException($message);
        }
        fclose($stream);
        $ssl = stream_context_get_options($context)['ssl'] ?? null;
        $certificate = is_array($ssl) ? $ssl['peer_certificate'] ?? null : null;
        $key = $certificate instanceof \OpenSSLCertificate ? openssl_pkey_get_public($certificate) : false;
        $pem = $key === false ? null : (openssl_pkey_get_details($key)['key'] ?? null);
        if (!is_string($pem)) {
            throw new ConnectionException(sprintf('Cannot read the public key of the certificate of %s', $address));
        }
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $pem));

        return 'sha256//' . base64_encode(hash('sha256', $der, true));
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function urlHost(string $host): string
    {
        $address = preg_match('/^\[(.*)\]$/D', $host, $m) === 1 ? $m[1] : $host;
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '[' . $address . ']';
        }
        if (preg_match('/^[a-z0-9._-]+$/iD', $host) !== 1) {
            throw new \InvalidArgumentException(
                sprintf('%s is not a host name, an IPv4 address or an IPv6 address', var_export($host, true)),
            );
        }

        return $host;
    }

    /**
     * The path of the menu and the verb, each segment encoded.
     */
    private static function path(Command $command): string
    {
        $segments = explode('/', rtrim($command->menu, '/'));

        return implode('/', array_map(rawurlencode(...), [...$segments, $command->verb]));
    }

    /**
     * JSON whose strings carry the bytes of the values unchanged: they are encoded as if they were ISO-8859-1.
     *
     * @throws UnsupportedOperationException
     */
    private static function requestBody(Command $command): string
    {
        // numeric names become int keys, and the values of the attributes, unlike the two lists, must be strings
        $members = [];
        foreach ($command->attributes as $name => $value) {
            $members[$name] = self::encode($value);
        }
        if ($command->query !== null) {
            if ($command->verb !== 'print') {
                throw new UnsupportedOperationException(
                    sprintf('The REST API takes a query only with print, not with %s', $command->verb),
                );
            }
            $members['.query'] = self::encodeList(array_map(
                static fn (string $word): string => substr($word, 1),
                QueryWords::compile($command->query),
            ));
        }
        if ($command->proplist !== []) {
            $members['.proplist'] = self::encodeList($command->proplist);
        }
        // member by member: json_encode() would write numeric names as a list
        $json = [];
        foreach ($members as $name => $value) {
            $json[] = self::encode((string) $name) . ':' . $value;
        }

        return '{' . implode(',', $json) . '}';
    }

    /**
     * @param list<string> $values
     */
    private static function encodeList(array $values): string
    {
        return '[' . implode(',', array_map(self::encode(...), $values)) . ']';
    }

    private static function encode(string $value): string
    {
        $json = json_encode(
            iconv('ISO-8859-1', 'UTF-8', $value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        return (string) iconv('UTF-8', 'ISO-8859-1', $json);
    }

    /**
     * @throws AuthenticationException
     * @throws TrapException
     * @throws ProtocolException
     */
    private static function result(int $status, string $response): Result
    {
        if ($status === 401) {
            throw new AuthenticationException('The router refused the login (HTTP 401)');
        }
        // some versions of RouterOS send control characters in strings unescaped, which JSON does not allow
        $escapes = [];
        for ($i = 0; $i < 0x20; $i++) {
            $escapes[chr($i)] = sprintf('\u%04x', $i);
        }
        // whitespace after the JSON must survive the replacement, e.g. a final new line
        $json = json_decode((string) iconv('ISO-8859-1', 'UTF-8', strtr(rtrim($response, " \t\r\n"), $escapes)));

        if ($status >= 400 && $json instanceof \stdClass) {
            if (is_int($json->error ?? null)) {
                $json->error = (string) $json->error;
            }
            $trap = self::row($status, $json);
            $message = $trap['detail'] ?? $trap['message'] ?? null;
            if ($message !== null) {
                throw new TrapException($message, null, [$trap]);
            }
        }
        if ($status >= 200 && $status < 300) {
            if ($json instanceof \stdClass) {
                $row = self::row($status, $json);

                return array_keys($row) === ['ret']
                    ? new Result([], $row['ret'])
                    : new Result($row === [] ? [] : [$row]);
            }
            if (is_array($json)) {
                $rows = array_map(static fn (mixed $row): array => self::row($status, $row), array_values($json));

                return new Result(array_values(array_filter($rows, static fn (array $row): bool => $row !== [])));
            }
        }
        throw self::unexpected($status);
    }

    /**
     * @return array<string, string>
     * @throws ProtocolException
     */
    private static function row(int $status, mixed $json): array
    {
        if (!$json instanceof \stdClass) {
            throw self::unexpected($status);
        }
        $row = [];
        foreach (get_object_vars($json) as $name => $value) {
            if (!is_string($value)) {
                throw self::unexpected($status);
            }
            $row[self::decode($status, (string) $name)] = self::decode($status, $value);
        }

        return $row;
    }

    /**
     * The bytes of the router; the inverse of encode().
     *
     * @throws ProtocolException the string holds a code point above U+00FF (in UTF-8 it starts with a byte from 0xC4
     *                           up), which stands for no byte
     */
    private static function decode(int $status, string $value): string
    {
        if (preg_match('/[\xC4-\xFF]/', $value) === 1) {
            throw self::unexpected($status);
        }

        return (string) iconv('UTF-8', 'ISO-8859-1', $value);
    }

    private static function unexpected(int $status): ProtocolException
    {
        return new ProtocolException(sprintf(
            'Unexpected response (HTTP %d), not one of the REST API. RouterOS has the REST API since 7.1, over plain '
            . 'HTTP since 7.9, and it can be switched off (rest-plain, rest-secure)',
            $status,
        ));
    }
}
