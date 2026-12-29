<?php

declare(strict_types=1);

// Published Artifact Verification: proves that the distribution channel serves the qualified files of one version.
// Run it after the version is published, from a checkout that has its tag:
//
//   php scripts/release/verify-published-artifact.php --target=1.0.0-rc.1 --sha=<qualified SHA> --channel=<https URL> \
//       --evidence=<file of the release verification> --evidence-sha256=<hash in the acceptance record> --report=<new file>
//
// Exit status: 0 integrity PASS, 1 NOT PASS (the report names the cause), 64 wrong arguments. It has no default
// channel: name the one the Owner approved.

require_once __DIR__ . '/bootstrap.php';

use Maatify\Verification\Tooling\Release\PublishedArtifactVerifier;
use Maatify\Verification\Tooling\Release\ReleaseTarget;

const USAGE = 'usage: verify-published-artifact.php --target=<exact version> --sha=<qualified SHA> --channel=<https URL> --evidence=<file> --evidence-sha256=<hash> --report=<new file>';

$options = getopt('', ['target:', 'sha:', 'channel:', 'evidence:', 'evidence-sha256:', 'report:']);
$values = [];

foreach (['target', 'sha', 'channel', 'evidence', 'evidence-sha256', 'report'] as $name) {
    $value = $options[$name] ?? null;

    if (!is_string($value) || count($argv ?? []) !== 7) {
        fwrite(STDERR, USAGE . PHP_EOL);
        exit(64);
    }

    $values[$name] = $value;
}

$url = parse_url($values['channel']);
$errors = array_keys(array_filter([
    'The SHA is not a full commit SHA.' => preg_match('/\A[0-9a-f]{40}\z/', $values['sha']) !== 1,
    'The evidence hash is not a SHA-256.' => preg_match('/\A[0-9a-f]{64}\z/', $values['evidence-sha256']) !== 1,
    'The channel is not a plain https URL without credentials or a query.' => !is_array($url) || ($url['scheme'] ?? '') !== 'https' || !isset($url['host']) || array_diff_key($url, ['scheme' => 1, 'host' => 1, 'port' => 1, 'path' => 1]) !== [],
    'The evidence file cannot be read.' => !is_file($values['evidence']) || !is_readable($values['evidence']),
    'The report file exists already.' => file_exists($values['report']),
]));

$release = null;

try {
    $release = ReleaseTarget::parse($values['target']);
} catch (InvalidArgumentException $exception) {
    $errors[] = $exception->getMessage();
}

if ($errors !== [] || $release === null) {
    fwrite(STDERR, implode(PHP_EOL, [...$errors, USAGE]) . PHP_EOL);
    exit(64);
}

$report = (new PublishedArtifactVerifier(dirname(__DIR__, 2)))->verify(
    $release,
    $values['sha'],
    $values['channel'],
    (string) file_get_contents($values['evidence']),
    $values['evidence-sha256'],
);
$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
$written = file_put_contents($values['report'], $json) === strlen($json);

echo ReleaseTarget::PACKAGE . ' ' . $release->version . ' from ' . $values['channel'] . PHP_EOL;

if ($report['integrity'] === 'PASS' && $written) {
    echo 'Publication integrity: PASS' . PHP_EOL . 'Report SHA-256: ' . hash('sha256', $json) . PHP_EOL;
    exit(0);
}

echo $json . 'Publication integrity: NOT PASS' . PHP_EOL;

if (!$written) {
    fwrite(STDERR, 'Cannot write ' . $values['report'] . PHP_EOL);
}

exit(1);
