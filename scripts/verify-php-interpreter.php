<?php

declare(strict_types=1);

// Vendor-independent check of the PHP interpreter that actually runs (CI_WORKFLOW_STANDARD 7.1): a Stable release
// inside the package's technical range and, when a minor is given, of that minor. Run it before Composer.
//
//   php scripts/verify-php-interpreter.php [minor]     for example: php scripts/verify-php-interpreter.php 8.4
//
// It records which patch was tested. It is not a security check: the project that runs PHP owns that policy.

require_once __DIR__ . '/lib/PhpInterpreterGuard.php';

use Maatify\Verification\Tooling\PhpInterpreterGuard;

$arguments = array_slice($argv ?? [], 1);
if (count($arguments) > 1) {
    fwrite(STDERR, 'usage: verify-php-interpreter.php [minor]' . PHP_EOL);
    exit(64);
}

$result = (new PhpInterpreterGuard())->evaluate(PHP_VERSION, PHP_VERSION_ID, $arguments[0] ?? null);

foreach ($result['lines'] as $line) {
    echo $line . PHP_EOL;
}

if ($result['error'] !== null) {
    fwrite(STDERR, $result['error'] . PHP_EOL);
    exit(1);
}
