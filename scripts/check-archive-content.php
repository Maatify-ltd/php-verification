<?php

declare(strict_types=1);

/**
 * Checks the content of a built archive tree (the output of scripts/build-artifact-tree.sh): every file a consumer
 * needs is present and nothing that only governs or develops the repository is shipped. The check reads the tree
 * that was actually built, never the source repository.
 */
const REQUIRED = [
    'composer.json',
    'LICENSE',
    'README.md',
    'CHANGELOG.md',
    'SECURITY.md',
    'VERIFICATION_PACKAGE_REFERENCE.md',
    'llms.txt',
    'docs/guides/USAGE_GUIDE.md',
    'src',
    'schema',
    'examples',
];

const PROHIBITED = [
    'AGENTS.md',
    '.agents',
    '.claude',
    '.github',
    'docs/php-engineering-standards',
    'docs/decisions',
    'docs/design.md',
    'docs/build-plan.md',
    'docs/verification',
    'docs/verification-package-evidence',
    'composer.lock',
    'vendor',
    '.env',
];

$root = $argv[1] ?? '';

if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "usage: check-archive-content.php <archive tree>\n");
    exit(64);
}

$problems = [];

foreach (REQUIRED as $path) {
    if (!file_exists($root . '/' . $path)) {
        $problems[] = 'missing required: ' . $path;
    }
}

foreach (PROHIBITED as $path) {
    if (file_exists($root . '/' . $path)) {
        $problems[] = 'prohibited present: ' . $path;
    }
}

foreach ($problems as $problem) {
    fwrite(STDERR, $problem . PHP_EOL);
}

if ($problems !== []) {
    exit(1);
}

echo 'archive content ok' . PHP_EOL;
