<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/**
 * Simulates the `export-ignore` set of `.gitattributes` over the working tree and verifies
 * that no retained Markdown file keeps a relative link to an excluded or missing file
 * (COMPOSER_PACKAGE_STANDARD: exclusions must not leave broken local links).
 */
final class DistributionArchiveLinksTest extends TestCase
{
    public function testRetainedMarkdownHasNoRelativeLinkToAnExcludedOrMissingFile(): void
    {
        $root = dirname(__DIR__, 3);
        $excluded = self::exportIgnored($root);
        self::assertNotEmpty($excluded, 'No export-ignore entries found in .gitattributes.');

        $retained = [];
        foreach (self::files($root) as $path) {
            if (!self::isExcluded($path, $excluded)) {
                $retained[$path] = true;
            }
        }

        $broken = [];
        foreach (array_keys($retained) as $path) {
            if (!str_ends_with($path, '.md')) {
                continue;
            }
            preg_match_all('/\]\(([^)#\s]+)(?:#[^)]*)?\)/', (string) file_get_contents($root . '/' . $path), $links);
            foreach ($links[1] as $link) {
                if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $link) === 1) {
                    continue;
                }
                $target = self::normalize(dirname($path) . '/' . $link);
                $isDir = is_dir($root . '/' . $target);
                $exists = isset($retained[$target]) || ($isDir && !self::isExcluded($target, $excluded));
                if (!$exists) {
                    $broken[] = $path . ' -> ' . $link;
                }
            }
        }

        self::assertSame([], $broken, 'Retained documentation links to files missing from the distributed archive.');
    }

    /** @return list<string> */
    private static function exportIgnored(string $root): array
    {
        $entries = [];
        foreach (explode("\n", (string) file_get_contents($root . '/.gitattributes')) as $line) {
            if (preg_match('#^/(\S+)\s+export-ignore\s*$#', $line, $m) === 1) {
                $entries[] = rtrim($m[1], '/');
            }
        }

        return $entries;
    }

    /** @param list<string> $excluded */
    private static function isExcluded(string $path, array $excluded): bool
    {
        foreach ($excluded as $entry) {
            if ($path === $entry || str_starts_with($path, $entry . '/')) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return implode('/', $parts);
    }

    /** @return list<string> tracked-like files: everything outside untracked build output */
    private static function files(string $root): array
    {
        $skip = ['vendor', '.git', '.phpunit.cache'];
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if (in_array(explode('/', $relative)[0], $skip, true) || $relative === 'composer.lock' || $relative === '.php-cs-fixer.cache') {
                continue;
            }
            $files[] = $relative;
        }

        return $files;
    }
}
