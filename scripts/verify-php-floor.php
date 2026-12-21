<?php

declare(strict_types=1);

// Vendor-independent guard that verifies the ACTUAL installed PHP interpreter
// against the locally pinned std-php-runtime-security 1.0.0 canonical patch
// floors (8.4.28, 8.5.13) or the reviewed exact-patch branch evidence for 8.6 (see `APPROVED_PHP86_PATCH`).
// Runs before Composer installation or package checks and performs no network
// requests (CI_WORKFLOW_STANDARD 7.1, PHP_RUNTIME_SECURITY_STANDARD 1.0.0).

require_once __DIR__ . '/lib/PhpSecurityFloorGuard.php';

use Maatify\Verification\Tooling\PhpSecurityFloorGuard;

$guard = new PhpSecurityFloorGuard();
$result = $guard->evaluate(PHP_VERSION, PHP_VERSION_ID, dirname(__DIR__));

foreach ($result['lines'] as $line) {
    echo $line . PHP_EOL;
}

if (!$result['ok']) {
    fwrite(STDERR, ($result['error'] ?? 'PHP security floor guard failed.') . PHP_EOL);
    exit(1);
}
