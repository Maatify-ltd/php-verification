<?php

declare(strict_types=1);

// Deterministic constraint-boundary verification of composer.json `require.php`
// (CI_WORKFLOW_STANDARD 7.1, COMPOSER_PACKAGE_STANDARD 15.1). Uses Composer's
// own constraint semantics and only simulates versions: no insecure interpreter
// is installed or executed.

use Composer\Semver\Semver;

require __DIR__ . '/../vendor/autoload.php';

$composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
$require = is_array($composer) && is_array($composer['require'] ?? null)
    ? $composer['require']
    : null;
$constraint = $require !== null && is_string($require['php'] ?? null)
    ? $require['php']
    : null;
if ($constraint === null) {
    fwrite(STDERR, 'composer.json has no require.php constraint' . PHP_EOL);
    exit(1);
}

if (array_key_exists('php-64bit', $require)) {
    fwrite(STDERR, 'composer.json must not declare a php-64bit constraint (COMPOSER_PACKAGE_STANDARD 15.1)' . PHP_EOL);
    exit(1);
}

$cases = [
    ['8.3.99', false, 'below technical minimum 8.4.0'],
    ['8.4.0', true, 'technical minimum of 8.4'],
    ['8.4.27', true, '8.4 patch below current security floor (install-time technical eligibility)'],
    ['8.4.28', true, '8.4 canonical security floor'],
    ['8.5.0', true, 'technical minimum of 8.5'],
    ['8.5.12', true, '8.5 patch below current security floor (install-time technical eligibility)'],
    ['8.5.13', true, '8.5 canonical security floor'],
    ['8.6.0', true, 'current stable 8.6 minor'],
    ['8.7.0', true, 'forward-eligible PHP 8 minor'],
    ['8.99.0', true, 'upper forward-eligible PHP 8 minor'],
    ['9.0.0', false, 'next major boundary excluded'],
];

echo 'require.php: ' . $constraint . PHP_EOL;

$failed = false;
foreach ($cases as [$version, $expected, $label]) {
    $actual = Semver::satisfies($version, $constraint);
    $ok = $actual === $expected;
    $failed = $failed || !$ok;
    printf("%s  %-7s %s (%s)\n", $ok ? 'ok  ' : 'FAIL', $version, $expected ? 'accepted' : 'rejected', $label);
}

if ($failed) {
    fwrite(STDERR, 'require.php does not match the declared technical compatibility boundary: ' . $constraint . PHP_EOL);
    exit(1);
}
