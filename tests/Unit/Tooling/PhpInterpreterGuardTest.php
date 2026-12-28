<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use Maatify\Verification\Tooling\PhpInterpreterGuard;
use Maatify\Verification\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PhpInterpreterGuard.php';

/**
 * The interpreter check accepts any Stable release of the requested minor inside the package's technical range,
 * whatever its patch, and fails closed on everything else.
 */
final class PhpInterpreterGuardTest extends TestCase
{
    /** @return array<string, array{string, int, ?string}> */
    public static function acceptedInterpreters(): array
    {
        return [
            'first patch of the lowest minor' => ['8.4.0', 80400, '8.4'],
            'later patch' => ['8.5.14', 80514, '8.5'],
            '8.6 patch that nobody reviewed' => ['8.6.2', 80602, '8.6'],
            'two-digit patch' => ['8.6.12', 80612, '8.6'],
            'forward-eligible minor' => ['8.7.0', 80700, '8.7'],
            'no minor requested' => ['8.5.13', 80513, null],
        ];
    }

    #[DataProvider('acceptedInterpreters')]
    public function testAStableReleaseOfTheRequestedMinorPassesAndIsRecorded(string $version, int $versionId, ?string $minor): void
    {
        $result = (new PhpInterpreterGuard())->evaluate($version, $versionId, $minor);
        $output = implode("\n", $result['lines']);

        self::assertTrue($result['ok'], (string) $result['error']);
        self::assertNull($result['error']);
        self::assertStringContainsString('Installed PHP ' . $version . ' (PHP_VERSION_ID ' . $versionId . ')', $output);
        self::assertStringContainsString('Outcome: PASS', $output);
    }

    /** @return array<string, array{string, int, ?string, string}> */
    public static function rejectedInterpreters(): array
    {
        return [
            'development build' => ['8.4.28-dev', 80428, '8.4', 'not a Stable release'],
            'release candidate' => ['8.5.13RC1', 80513, '8.5', 'not a Stable release'],
            'alpha' => ['8.6.0alpha1', 80600, '8.6', 'not a Stable release'],
            'undetermined version' => ['', 0, '8.4', 'not a Stable release'],
            'trailing newline' => ["8.4.28\n", 80428, '8.4', 'not a Stable release'],
            'PHP_VERSION and PHP_VERSION_ID disagree' => ['8.4.28', 80427, '8.4', 'does not match PHP_VERSION_ID'],
            'another minor than requested' => ['8.5.13', 80513, '8.4', 'not a release of the requested minor 8.4'],
            'below the technical minimum' => ['8.3.37', 80337, '8.3', 'outside the technical range'],
            'next major' => ['9.0.0', 90000, '9.0', 'outside the technical range'],
            'next major with an accepted minor number' => ['9.4.0', 90400, null, 'outside the technical range'],
            'empty requested minor' => ['8.4.28', 80428, '', 'is not of the form 8.4'],
            'requested patch instead of a minor' => ['8.4.28', 80428, '8.4.28', 'is not of the form 8.4'],
        ];
    }

    #[DataProvider('rejectedInterpreters')]
    public function testEveryOtherInterpreterFailsClosed(string $version, int $versionId, ?string $minor, string $expectedError): void
    {
        $result = (new PhpInterpreterGuard())->evaluate($version, $versionId, $minor);

        self::assertFalse($result['ok']);
        self::assertStringContainsString($expectedError, (string) $result['error']);
        self::assertStringContainsString('Outcome: FAIL', implode("\n", $result['lines']));
    }

    public function testTheTechnicalRangeIsTheOneComposerDeclares(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['require']);

        self::assertSame('^8.4', $composer['require']['php'], 'Update PhpInterpreterGuard together with require.php.');
    }

    public function testTheCommandRunsWithoutVendorAndReportsTheRunningInterpreter(): void
    {
        $running = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

        $passed = self::runCopiedCommand([$running]);
        self::assertSame(0, $passed['status'], $passed['stderr']);
        self::assertStringContainsString('Installed PHP ' . PHP_VERSION, $passed['stdout']);
        self::assertStringContainsString('Outcome: PASS', $passed['stdout']);

        $refused = self::runCopiedCommand(['8.99']);
        self::assertSame(1, $refused['status']);
        self::assertStringContainsString('not a release of the requested minor 8.99', $refused['stderr']);

        self::assertSame(64, self::runCopiedCommand([$running, 'extra'])['status']);
    }

    /**
     * @param list<string> $arguments
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function runCopiedCommand(array $arguments): array
    {
        $root = dirname(__DIR__, 3);
        $fixture = sys_get_temp_dir() . '/maatify-php-interpreter-' . bin2hex(random_bytes(6));
        $command = $fixture . '/verify-php-interpreter.php';
        $guard = $fixture . '/lib/PhpInterpreterGuard.php';

        try {
            self::assertTrue(mkdir($fixture . '/lib', 0700, true));
            self::assertTrue(copy($root . '/scripts/verify-php-interpreter.php', $command));
            self::assertTrue(copy($root . '/scripts/lib/PhpInterpreterGuard.php', $guard));

            $result = ProcessRunner::run([PHP_BINARY, $command, ...$arguments], $fixture, []);

            return ['status' => $result['status'], 'stdout' => $result['stdout'], 'stderr' => $result['stderr']];
        } finally {
            @unlink($command);
            @unlink($guard);
            @rmdir($fixture . '/lib');
            @rmdir($fixture);
        }
    }
}
