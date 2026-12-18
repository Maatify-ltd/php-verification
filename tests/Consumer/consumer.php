<?php

declare(strict_types=1);

// Consumer Verification Harness, installation-boundary stage (P0).
//
// Runs in a clean consumer project that installed maatify/php-verification as a
// Composer dependency (scripts/verify-consumer.sh). Only the Composer
// autoloader is used; nothing is required from the package's src/, autoload-dev
// or test bootstrap. The package has no public API yet, so this stage proves the
// installation boundary and the real database boundary only. The realistic
// public-API workflow is added together with the public contract and engine
// (P1/P3); this file is not evidence of that workflow.

use Composer\InstalledVersions;

function refuse(string $reason): never
{
    fwrite(STDERR, 'Refusing to run the consumer harness: ' . $reason . '.' . PHP_EOL);
    exit(2);
}

function check(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
    echo 'ok   ' . $label . PHP_EOL;
}

// Destructive-run guard (self-contained): loopback host, fixed database and
// user, and the per-run marker database created by scripts/with-integration-db.sh.
$dsn = (string) getenv('VERIFICATION_INTEGRATION_DB_DSN');
$user = (string) getenv('VERIFICATION_INTEGRATION_DB_USER');
$token = (string) getenv('VERIFICATION_INTEGRATION_RUN_TOKEN');

// Exactly one canonical DSN shape, so the validated fields are the fields PDO uses
// (no duplicate keys, unix_socket, extra parameters or reordering).
if (preg_match('/\Amysql:host=(127\.0\.0\.1|::1|localhost);port=([0-9]{1,5});dbname=verification_integration;charset=utf8mb4\z/D', $dsn, $parts) !== 1) {
    refuse('the DSN is not the single canonical loopback shape mysql:host=<loopback>;port=<port>;dbname=verification_integration;charset=utf8mb4');
}
if ((int) $parts[2] < 1 || (int) $parts[2] > 65535) {
    refuse('the DSN port is out of range');
}
if ($user !== 'verification_it') {
    refuse('the user is not verification_it');
}
if (preg_match('/^[0-9a-f]{16}$/', $token) !== 1) {
    refuse('VERIFICATION_INTEGRATION_RUN_TOKEN is missing or malformed');
}

$pdo = new PDO($dsn, $user, (string) getenv('VERIFICATION_INTEGRATION_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$marker = $pdo->query('SHOW DATABASES');
$databases = $marker === false ? [] : $marker->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('maatify_it_' . $token, $databases, true)) {
    refuse('the run marker database is absent, so this is not the disposable instance of this run');
}

// The harness runs from the consumer project root.
require getcwd() . '/vendor/autoload.php';

$package = 'maatify/php-verification';
check(InstalledVersions::isInstalled($package), 'package installed through Composer as a dependency');
check(!in_array($package, [InstalledVersions::getRootPackage()['name']], true), 'consumer root is separate from the package root');

$path = InstalledVersions::getInstallPath($package);
check(is_string($path) && is_file($path . '/composer.json'), 'package artifact is present in vendor/');
foreach (['maatify/exceptions', 'maatify/php-persistence', 'maatify/shared-common', 'psr/log'] as $dependency) {
    check(InstalledVersions::isInstalled($dependency), 'declared dependency resolved: ' . $dependency);
}

foreach (['AGENTS.md', '.agents', '.claude', 'docs/php-engineering-standards', 'docs/decisions'] as $governance) {
    check(is_string($path) && !file_exists($path . '/' . $governance), 'repository-only governance asset absent from artifact: ' . $governance);
}
check(is_string($path) && is_dir($path . '/schema'), 'schema/ install assets ship with the artifact');

check(!class_exists('Maatify\\Verification\\Tests\\Support\\ProcessRunner', true), 'package autoload-dev is not available to the consumer');

$versionStatement = $pdo->query('SELECT VERSION()');
$version = $versionStatement === false ? '' : (string) $versionStatement->fetchColumn();
check(str_starts_with($version, '11.4.'), 'real database boundary reachable: MariaDB ' . $version);
echo 'Consumer installation-boundary workflow completed.' . PHP_EOL;
