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

/** Excluded assets that a script shipped in the archive must not read: it would fail there for every consumer of it. */
const EXCLUDED_INPUTS = [
    'docs/php-engineering-standards',
    'docs/decisions',
    'docs/verification',
    'docs/design.md',
    'docs/build-plan.md',
    '.github',
];

/** @return list<string> Every string of a Composer scripts section, nested lists included. */
function scriptStrings(mixed $value): array
{
    if (is_string($value)) {
        return [$value];
    }

    $strings = [];

    foreach (is_array($value) ? $value : [] as $item) {
        array_push($strings, ...scriptStrings($item));
    }

    return $strings;
}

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

$manifest = json_decode((string) @file_get_contents($root . '/composer.json'), true);
$commands = is_array($manifest) ? scriptStrings($manifest['scripts'] ?? []) : [];

if (!is_array($manifest)) {
    $problems[] = 'composer.json is not valid JSON';
}

foreach ($commands as $command) {
    preg_match_all('#scripts/[A-Za-z0-9_./-]*[A-Za-z0-9_]#', $command, $referenced);

    foreach ($referenced[0] as $path) {
        if (!file_exists($root . '/' . $path)) {
            $problems[] = 'composer script runs a file the archive does not ship: ' . $path;
        }
    }

    foreach (EXCLUDED_INPUTS as $input) {
        if (str_contains($command, $input)) {
            $problems[] = 'composer script reads an excluded asset: ' . $input . ' in "' . $command . '"';
        }
    }
}

if (is_dir($root . '/scripts')) {
    $tooling = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/scripts', FilesystemIterator::SKIP_DOTS));

    foreach ($tooling as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getFilename() === 'check-archive-content.php') {
            continue;
        }

        $content = (string) file_get_contents($file->getPathname());

        foreach (EXCLUDED_INPUTS as $input) {
            if (str_contains($content, $input)) {
                $problems[] = 'shipped script reads an excluded asset: ' . $input . ' in ' . substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
}

foreach ($problems as $problem) {
    fwrite(STDERR, $problem . PHP_EOL);
}

if ($problems !== []) {
    exit(1);
}

echo 'archive content ok' . PHP_EOL;
