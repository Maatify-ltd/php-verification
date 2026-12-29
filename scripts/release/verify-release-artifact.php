<?php

declare(strict_types=1);

// Release Artifact Verification, the mechanical part, for one exact version and one exact commit. Run it from a clean
// checkout of that commit:
//
//   php scripts/release/verify-release-artifact.php --target=1.0.0-rc.1 --sha=<full commit SHA> --evidence=<new file>
//
// Exit status: 0 every mechanical check passed, 1 one failed or could not be made, 64 wrong arguments. A pass does not
// qualify a release: the Lead still reviews the files and records the acceptance with the SHA-256 of the evidence.

require_once __DIR__ . '/bootstrap.php';

use Maatify\Verification\Tooling\Release\ReleaseArtifactVerifier;
use Maatify\Verification\Tooling\Release\ReleaseTarget;

$options = getopt('', ['target:', 'sha:', 'evidence:']);
$target = $options['target'] ?? null;
$sha = $options['sha'] ?? null;
$evidence = $options['evidence'] ?? null;

if (!is_string($target) || !is_string($sha) || !is_string($evidence) || count($argv ?? []) !== 4 || preg_match('/\A[0-9a-f]{40}\z/', $sha) !== 1) {
    fwrite(STDERR, 'usage: verify-release-artifact.php --target=<exact version> --sha=<full commit SHA> --evidence=<new file>' . PHP_EOL);
    exit(64);
}

try {
    $release = ReleaseTarget::parse($target);
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(64);
}

if (file_exists($evidence)) {
    fwrite(STDERR, 'The evidence file exists already: ' . $evidence . PHP_EOL);
    exit(64);
}

try {
    $result = (new ReleaseArtifactVerifier(dirname(__DIR__, 2)))->verify($release, $sha);
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

    if (file_put_contents($evidence, $json) !== strlen($json)) {
        throw new RuntimeException('Cannot write ' . $evidence);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Not verified: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

echo ReleaseTarget::PACKAGE . ' ' . $release->version . ' at ' . $sha . PHP_EOL;

foreach ($result['components'] as $obligation => $component) {
    echo str_pad($obligation, 18) . $component['status'] . PHP_EOL;

    foreach ($component['problems'] as $problem) {
        echo '  - ' . $problem . PHP_EOL;
    }
}

echo 'Left to the Lead: ' . implode(', ', $result['leadReview']) . PHP_EOL;
echo 'Evidence SHA-256: ' . hash('sha256', $json) . PHP_EOL;
echo 'Mechanical result: ' . $result['mechanical'] . ' (not a release qualification)' . PHP_EOL;

exit($result['mechanical'] === 'PASS' ? 0 : 1);
