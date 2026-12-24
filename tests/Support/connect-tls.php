<?php

/**
 * RestTransport::connect() in a process with its own php.ini values: php connect-tls.php <port> [<capath>].
 * Prints `connected`, or the class of the exception.
 */

declare(strict_types=1);

use Lossik\Mikrotik\Rest\RestOptions;
use Lossik\Mikrotik\Rest\RestTransport;
use Lossik\Mikrotik\Rest\TlsOptions;

require __DIR__ . '/../../vendor/autoload.php';

/** @var array{0: string, 1: string, 2?: string} $argv */
try {
    RestTransport::connect('127.0.0.1', 'admin', 'x', new RestOptions(
        port: (int) $argv[1],
        tls: TlsOptions::verified(capath: $argv[2] ?? null),
    ));
    echo 'connected';
} catch (\Exception $e) {
    echo $e::class;
}
