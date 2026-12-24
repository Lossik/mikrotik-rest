# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project follows
[Semantic Versioning](https://semver.org/).

## [3.0.1] - 2026-12-24

### Fixed

- `TlsOptions::verified(capath:)` without `cafile`: an empty or broken file under a hashed name that sorted before the
  certificates made `connect()` fail, although the directory held a valid one.
- `TlsOptions::verified(capath:)` with a directory whose own name holds `:` (on Windows `;`): the name was read as a
  list of directories, and those were trusted. It now throws `\InvalidArgumentException`.

## [3.0.0] - 2026-12-24

The first release. The major number follows the line of `lossik/device-communication` 3.x, `lossik/mikrotik-api` and
`lossik/mikrotik-ssh`.

### Added

- `RestTransport`, the RouterOS REST API (RouterOS 7.1 and newer) as a `Lossik\DeviceCommunication\Transport`: every
  command is one `POST /rest/<menu>/<verb>`.
- `RestOptions`: HTTPS (default) or plain HTTP, port, `connectTimeout`, `responseTimeout`, `tls`.
- `TlsOptions`: `verified()` with a CA file or directory, `fingerprint()`, `unverified()`.
- Supported are only patched PHP releases: 8.2.36+, 8.3.37+, 8.4.28+ and 8.5.13+.
