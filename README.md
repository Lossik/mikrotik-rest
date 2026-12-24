# lossik/mikrotik-rest

PHP client for the MikroTik RouterOS REST API (`/rest` on the `www-ssl` or `www` service, RouterOS 7.1 and newer),
built on [`lossik/device-communication`](https://github.com/Lossik/device-communication): `RestTransport` is the REST
implementation of its `Transport`, and you talk to the router through its `Client` and `Menu`. It is the sibling of
[`lossik/mikrotik-api`](https://github.com/Lossik/mikrotik-api): code written against `Client` runs on either, apart
from the [differences](#differences-from-mikrotik-api) below.

## Requirements

- **PHP** `^8.2`. Supported are only patched releases: **8.2.36+, 8.3.37+, 8.4.28+ and 8.5.13+**.
- **Extensions**: `ext-curl`, `ext-iconv`, `ext-openssl`.
- **RouterOS** 7.1 or newer for HTTPS. Plain HTTP needs a newer one (7.9 according to the RouterOS changelog; 7.1 does
  not have it). RouterOS 6 has no REST API: use `lossik/mikrotik-api`.

```
composer require lossik/mikrotik-rest
```

## Preparing the router

- The `www-ssl` service is disabled on a fresh router and has no certificate. Add and sign one, then enable the service
  with it (`/ip/service/set www-ssl certificate=<name> disabled=no`). `/certificate print` shows the fingerprint of the
  certificate.
- The user needs the policies `read`, `api` and `rest-api`, and `write` for changes.
- Give every client its own user: the router runs the commands of one user one after another, so a long command of one
  client makes the others wait, and they can end with it.

## Quick start

A router with a self-signed certificate is pinned by its fingerprint:

```php
use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\Query;
use Lossik\Mikrotik\Rest\RestOptions;
use Lossik\Mikrotik\Rest\RestTransport;
use Lossik\Mikrotik\Rest\TlsOptions;

$options = new RestOptions(tls: TlsOptions::fingerprint('5f3c…'));   // 64 hex digits
$transport = RestTransport::connect('192.0.2.1', 'api-user', 'secret', $options);
$client = new Client($transport);

// rows are lists of string => string; the proplist limits the returned properties
$addresses = $client->menu('/ip/address')->print(Query::where('interface', 'ether1'), proplist: ['.id', 'address']);

// conditions combine
$some = $client->menu('/interface')->print(Query::or(Query::where('name', 'ether1'), Query::where('name', 'ether2')));
$row = $client->menu('/queue/tree')->first(Query::where('name', 'q1'));   // ?array: null = nothing matches

$id = $client->menu('/ip/arp')->add(['address' => '192.0.2.2', 'interface' => 'ether1']);   // "*9A"

// update() and delete() print the matching .id values first, then send one set / remove for all of them (for the
// first one only with onlyFirst: true); they return the number of items and send nothing when none match
$changed = $client->menu('/ip/firewall/nat')->update(Query::where('comment', 'x'), ['disabled' => 'yes']);
$removed = $client->menu('/ppp/secret')->delete(Query::where('name', 'u1'), onlyFirst: true);

// any other verb of a menu; the ID of an item goes to the attribute .id
$client->menu('/system/identity')->run('set', ['name' => 'R1']);
$client->menu('/interface')->run('disable', ['.id' => '*5']);

$version = $client->version();   // null when the router returns none

$transport->close();
```

`connect()` sends one `/system/identity/print`, so a wrong password or a missing `read`, `api` or `rest-api` policy
shows up at once; a missing `write` only with the first change.

Values are strings as RouterOS sends them (`true`, `1500`, `10.0.0.1/24`), and they pass as bytes in both directions:
nothing is converted to or from another charset.

## Options

`RestTransport::connect(string $host, string $user, string $password, RestOptions $options = new RestOptions())`.

The host is a name, an IPv4 address or an IPv6 address, without a port. Names may hold `a-z`, `0-9`, `.`, `_` and `-`
(write international names in punycode); IPv6 zone IDs (`fe80::1%eth0`) are not supported. The user name cannot contain
`:`, neither it nor the password a NUL byte.

| option | default | meaning |
|---|---|---|
| `https` | `true` | `false` = plain HTTP: **the password travels in clear text in every request** |
| `port` | `null` | `null` = 443, or 80 without HTTPS |
| `connectTimeout` | `10.0` | seconds for opening a connection, the TLS handshake included |
| `responseTimeout` | `75.0` | seconds for a response; the whole request, connecting included, may take `connectTimeout` + `responseTimeout` |
| `tls` | `null` | how the router is authenticated, see below; `null` = `TlsOptions::verified()`. Only with HTTPS |

Both limits are between 0.001 and 1000000 seconds. RouterOS ends a command after about 60 s on its own; keep
`responseTimeout` above that, otherwise you lose the router's answer and do not know how the command ended.

A proxy set in the environment is not used.

## TLS

| factory | what it checks |
|---|---|
| `TlsOptions::verified(?string $cafile = null, ?string $capath = null)` | the certificate chain and the host name. With a CA file or directory **only** what is in them counts |
| `TlsOptions::fingerprint(string $sha256)` | only the certificate with this SHA-256 fingerprint; chain and host name are not checked |
| `TlsOptions::unverified()` | **nothing** |

- `verified()` without arguments uses the CA certificates cURL uses in PHP: `openssl.cafile` or `curl.cainfo` of
  php.ini, otherwise the default of cURL (on Windows set one of them).
- `verified()`: the certificate has to name the host you connect to (in its `subjectAltName`). A CA directory uses the
  hashed file names of `openssl rehash`. The name of a CA file given without a directory must not hold `:` (on
  Windows `;`), `verified()` throws `\InvalidArgumentException`: cURL would trust the directories the name splits
  into. Restricting the trust to your CA file or directory was verified with cURL built on OpenSSL; with another TLS
  library of cURL check it before relying on it. The name of a CA directory must not hold `:` (on Windows `;`)
  either, `verified()` throws `\InvalidArgumentException` for such an existing directory.
- `fingerprint()`: `connect()` checks the fingerprint on a connection of its own (so it opens two, each with its own
  `connectTimeout`), before the password is sent. From then on the transport checks the public key: a certificate
  renewed with the same key is accepted until the next `connect()`.
- `unverified()` **is dangerous**: anyone on the way can pose as the router and read the password. It also connects to
  a `www-ssl` without a certificate (anonymous Diffie-Hellman, TLS 1.2).

## Errors

All runtime errors implement `Lossik\DeviceCommunication\CommunicationException`. Programming errors do not:
`\InvalidArgumentException` (host, user name, password, options) and `UnsupportedOperationException` (`listen`, a
refused query). Nothing is sent then. A malformed fingerprint or a CA directory without certificates shows up in
`connect()` as a `ConnectionException`, also with nothing sent.

| exception | when | transport |
|---|---|---|
| `TrapException` | the router refused the command or ended it with an error (its message; `category` is always `null`) | stays open |
| `AuthenticationException` | HTTP 401, from `connect()` or from any later command | stays open |
| `TimeoutException` | `->limit` is `connectTimeout` or `responseTimeout` | closed |
| `ProtocolException` | the answer is not one of the REST API (RouterOS too old, REST switched off on a running web service, another web server) | closed |
| `ConnectionException` | unreachable (also a disabled `www` / `www-ssl`), refused TLS handshake, lost connection | closed |

`TimeoutException` and `ProtocolException` extend `ConnectionException`, so catch them first. A closed transport does
not reconnect; call `connect()` again.

A status 401 does not always mean a wrong password: a missing `rest-api` policy (on 7.1 `api`) gives it too, and after
many wrong passwords the router may refuse a right one for a moment. A missing `read`, or a missing `api` on newer versions, is
a `TrapException` ("not enough permissions (9)", "not allowed (9)").

**A change is never sent twice.** Only a `print` may be: cURL repeats it when the router has closed the reused
connection. After a `TimeoutException`, a `ConnectionException` or a `ProtocolException` a change may or may not have
been made on the router; read its state before doing it again. A `TrapException` does not prove that nothing changed
either: `set` on several IDs can change the existing ones and then report `Not Found` for a missing one, and "Session
closed" means the router cut the command off.

## Differences from mikrotik-api

- A command on an ID that does not exist says `Not Found` (the API: `no such item (4)`), and `category` is always
  `null`.
- A command that runs longer than about 60 s (a `ping` without `count`, …) ends with a `TrapException` "Session
  closed".
- A `Query` in a `Command` of your own works only with the verb `print`, any other throws
  `UnsupportedOperationException` (`update()` and `delete()` are not affected, they print first).
- HTTPS with verification is the default (mikrotik-api defaults to plain TCP), and `verified()` has no `peerName`.
- Attribute values must be strings, as the contract says; another type ends with a `TypeError`.
- `TrapException::traps()` always holds one entry: the router's reason is in `detail` (also the exception message),
  `message` is the HTTP status text.
- There is no `listen` (the REST API does not stream) and no `charset` option.
- The router limits the size of a request: 60 kB passed, 200 kB was refused with a `TrapException` "Payload Too Large"
  and nothing was changed. `update()` and `delete()` over very many items have to be split.
- Every command except `print` opens a new connection, so that cURL can never send a change twice. With HTTPS that is
  a TLS handshake each time: change many items with one `update()`, and use the API where that is too slow.
- RouterOS 7.1 may accept the old password for a while after it has been changed.

## Tests

`composer test` runs the tests against a fake router, without any device. The live tests run against a MikroTik CHR
(not hardware) in QEMU, inside a container; see [tools/chr/README.md](tools/chr/README.md). The CI on GitHub runs them
on every 7.x release listed in [tools/chr/versions.txt](tools/chr/versions.txt), 7.1 to 7.25rc3; other releases are not
tested. How cURL handles TLS was measured with OpenSSL on Linux.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

MIT
