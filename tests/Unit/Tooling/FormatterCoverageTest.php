<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use FilesystemIterator;
use PhpCsFixer\Config;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The formatter that `composer format:check` runs must cover every PHP file of the repository: a file outside it is
 * never checked and drifts unnoticed. The only exemption is a file that is pinned by a recorded hash and therefore
 * must stay byte-for-byte as pinned.
 */
final class FormatterCoverageTest extends TestCase
{
    /** Pinned by SHA-256 in the Standards Manifest; reformatting it would invalidate the pin. */
    private const array PINNED_EXEMPT = ['.agents/helpers/maatify-governance-context.php'];

    /** @return list<string> */
    private static function phpFiles(string $root): array
    {
        $skip = ['vendor', '.git', '.phpunit.cache'];
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), $skip, true),
        ));
        $files = [];

        foreach ($iterator as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);

            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($files);

        return $files;
    }

    public function testEveryPhpFileIsFormattedExceptThePinnedOne(): void
    {
        $root = dirname(__DIR__, 3);
        $config = require $root . '/.php-cs-fixer.php';
        self::assertInstanceOf(Config::class, $config);

        $covered = [];

        foreach ($config->getFinder() as $file) {
            $covered[] = substr($file->getPathname(), strlen($root) + 1);
        }

        $uncovered = array_values(array_diff(self::phpFiles($root), $covered, self::PINNED_EXEMPT));

        self::assertSame([], $uncovered, 'These PHP files are outside the formatter.');
    }

    public function testThePinnedExemptionIsReallyOutsideTheFormatter(): void
    {
        $root = dirname(__DIR__, 3);
        $config = require $root . '/.php-cs-fixer.php';
        self::assertInstanceOf(Config::class, $config);

        foreach ($config->getFinder() as $file) {
            self::assertNotContains(substr($file->getPathname(), strlen($root) + 1), self::PINNED_EXEMPT);
        }
    }
}
