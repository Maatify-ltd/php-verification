<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The exception contract of the source tree (PACKAGE_BUILDING_STANDARD section 7, D2):
 *
 * - every failure the library throws belongs to its family: no source file throws a generic SPL exception, so there
 *   is no "impossible state" exemption and no call site that avoids a classification by throwing a bare class. The
 *   shipped examples throw none either, because consumers copy them;
 * - a catch-all is never a way to convert: the only `catch (Throwable)` blocks are the ones listed here, each of which
 *   rethrows the original, classifies by evidence (`TransientFailure`), is a best-effort cleanup that must not mask
 *   the primary error, or reports what a conformance probe saw. A new one must be added here on purpose.
 */
final class ExceptionContractGuardTest extends TestCase
{
    private const array GENERIC = [
        'Exception', 'Error', 'LogicException', 'RuntimeException', 'InvalidArgumentException', 'DomainException',
        'UnexpectedValueException', 'OutOfBoundsException', 'OutOfRangeException', 'LengthException', 'RangeException',
        'OverflowException', 'UnderflowException', 'BadMethodCallException', 'BadFunctionCallException',
    ];

    /** @var array<string, int> The deliberate `catch (Throwable)` blocks per file. */
    private const array CATCH_ALL = [
        // The shipped conformance harnesses record what an implementation throws as a violation line: they report it,
        // they do not convert or hide it.
        'Contract/Conformance/IssuanceThrottleConformance.php' => 3,
        'Contract/Conformance/ReadCacheConformance.php' => 3,
        // Rethrow-or-classify blocks, the best-effort `releaseUnissued`, and the three steps that run after the work they
        // follow is final (the actor lookup and the cache drop of `afterFlowWrite`/`dropCache`, the throttle erasure):
        // those log by class (a defect at error level) and never replace a committed result or the primary error; one more is
        // the guarded logger call itself (`log()`, and the same in purge, the read-cache access and the handle): a logger
        // that throws must not fail the operation it reports on. `eraseActor` rethrows the original failure after
        // dropping the cached views of what was already erased.
        'Service/CoreVerificationService.php' => 14,
        'Service/PurgeExpiredCodes.php' => 2,
        'Service/ReadCacheAccess.php' => 1,
        'Service/ReservationCacheHandle.php' => 2,
    ];

    /** @return array<string, string> Path relative to the directory => source. */
    private static function sources(string $directory = 'src'): array
    {
        $root = dirname(__DIR__, 3) . '/' . $directory;
        $sources = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $sources[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($sources);

        return $sources;
    }

    #[TestWith(['src', 'use the library family.'])]
    #[TestWith(['examples', 'end the example with exampleFail() instead.'])]
    public function testNoShippedFileThrowsAGenericExceptionClass(string $directory, string $instead): void
    {
        $pattern = '~\bthrow\s+new\s+\\\\?(' . implode('|', self::GENERIC) . ')\s*\(~';
        $sources = self::sources($directory);
        self::assertNotSame([], $sources, $directory . ' holds no PHP file.');

        foreach ($sources as $path => $code) {
            self::assertSame(0, preg_match($pattern, $code, $match), $directory . '/' . $path . ' throws a generic ' . ($match[1] ?? '') . ': ' . $instead);
        }
    }

    public function testTheCatchAllBlocksAreExactlyTheDeliberateOnes(): void
    {
        $found = [];

        foreach (self::sources() as $path => $code) {
            $count = preg_match_all('~catch\s*\(\s*\\\\?(Throwable|Exception|Error)\b~', $code);

            if ($count > 0) {
                $found[$path] = $count;
            }
        }

        self::assertSame(self::CATCH_ALL, $found, 'A catch-all must rethrow, classify by evidence or be a documented best-effort cleanup.');
    }
}
