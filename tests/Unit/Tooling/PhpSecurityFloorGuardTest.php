<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use Maatify\Verification\Tooling\PhpSecurityFloorGuard;
use Maatify\Verification\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PhpSecurityFloorGuard.php';

/**
 * Positive and negative verification of the vendor-independent PHP runtime
 * security guard against the locally pinned std-php-runtime-security 1.0.0
 * floors and reviewed PHP 8.6.1 branch evidence.
 */
final class PhpSecurityFloorGuardTest extends TestCase
{
    private PhpSecurityFloorGuard $guard;
    private string $repoRoot;

    protected function setUp(): void
    {
        $this->guard = new PhpSecurityFloorGuard();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    /** @return array<string, array{string, int, string}> */
    public static function acceptedVersions(): array
    {
        return [
            '8.4 exact floor' => ['8.4.28', 80428, 'canonical floor 8.4.28'],
            '8.4 above floor' => ['8.4.29', 80429, 'canonical floor 8.4.28'],
            '8.5 exact floor' => ['8.5.13', 80513, 'canonical floor 8.5.13'],
            '8.5 above floor' => ['8.5.14', 80514, 'canonical floor 8.5.13'],
            '8.6 exact reviewed patch' => ['8.6.1', 80601, 'reviewed official branch evidence for exact patch 8.6.1'],
        ];
    }

    #[DataProvider('acceptedVersions')]
    public function testAcceptedVersionsPassAndReportPolicyIdentity(string $version, int $versionId, string $expectedBasis): void
    {
        $result = $this->guard->evaluate($version, $versionId, $this->repoRoot);
        $output = implode("\n", $result['lines']);

        self::assertTrue($result['ok'], (string) $result['error']);
        self::assertNull($result['error']);
        self::assertStringContainsString('Installed PHP ' . $version . ' (PHP_VERSION_ID ' . $versionId . ')', $output);
        self::assertStringContainsString('std-php-runtime-security 1.0.0', $output);
        self::assertStringContainsString('8e44983ec6bdb63f53769f79ce137a1c530cad61', $output);
        self::assertStringContainsString($expectedBasis, $output);
        self::assertStringContainsString('Outcome: PASS', $output);
    }

    /** @return array<string, array{string, int, string}> */
    public static function rejectedVersions(): array
    {
        return [
            '8.4 below floor' => ['8.4.27', 80427, 'below the canonical security patch floor 8.4.28'],
            '8.4 zero patch' => ['8.4.0', 80400, 'below the canonical security patch floor 8.4.28'],
            '8.5 below floor' => ['8.5.12', 80512, 'below the canonical security patch floor 8.5.13'],
            '8.5 zero patch' => ['8.5.0', 80500, 'below the canonical security patch floor 8.5.13'],
            'prerelease dev' => ['8.4.28-dev', 80428, 'prerelease or non-canonical'],
            'prerelease RC' => ['8.5.13RC1', 80513, 'prerelease or non-canonical'],
            'prerelease alpha' => ['8.6.0alpha1', 80600, 'prerelease or non-canonical'],
            'PHP_VERSION and PHP_VERSION_ID mismatch' => ['8.4.28', 80427, 'does not match PHP_VERSION_ID'],
            'below technical minimum / unsupported package minor 8.3' => ['8.3.37', 80337, 'below the package technical minimum PHP 8.4 (unsupported minor)'],
            'future minor without basis 8.7' => ['8.7.0', 80700, 'no canonical security floor'],
            '8.6 older patch 8.6.0 (affected by the 8.6.1 advisories)' => ['8.6.0', 80600, 'does not match the exact reviewed PHP 8.6 evidence patch 8.6.1'],
            '8.6 unreviewed newer patch 8.6.2' => ['8.6.2', 80602, 'does not match the exact reviewed PHP 8.6 evidence patch 8.6.1'],
        ];
    }

    #[DataProvider('rejectedVersions')]
    public function testRejectedVersionsFailClosed(string $version, int $versionId, string $expectedError): void
    {
        $result = $this->guard->evaluate($version, $versionId, $this->repoRoot);
        $output = implode("\n", $result['lines']);

        self::assertFalse($result['ok']);
        self::assertNotNull($result['error']);
        self::assertStringContainsString($expectedError, $result['error']);
        self::assertStringContainsString('Outcome: FAIL', $output);
    }

    public function testPhp86FailsClosedWhenEvidenceFileIsMissing(): void
    {
        $missing = sys_get_temp_dir() . '/maatify-missing-php-8.6-' . bin2hex(random_bytes(6)) . '.json';
        $result = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $missing);

        self::assertFalse($result['ok']);
        self::assertNotNull($result['error']);
        self::assertStringContainsString('missing', $result['error']);
    }

    public function testPhp86FailsClosedWhenEvidenceFileIsCorruptOrMismatched(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-');
        self::assertIsString($tmp);

        try {
            file_put_contents($tmp, '{not valid json');
            $corrupt = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($corrupt['ok']);
            self::assertStringContainsString('SHA-256 mismatch', (string) $corrupt['error']);

            $mismatched = json_encode([
                'reviewed_on' => '2026-12-17',
                'php_version' => '8.6.1',
                'release_date' => '2026-12-17',
                'advisory_count' => 1,
                'range_count' => 1,
                'advisories' => [
                    ['ghsa_id' => 'GHSA-test-0000-0001', 'published_at' => '2026-12-17T00:00:00Z', 'ranges' => ['< 8.6.1']],
                ],
            ], JSON_THROW_ON_ERROR);
            file_put_contents($tmp, $mismatched);

            $advisoryHit = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($advisoryHit['ok']);
            self::assertStringContainsString('SHA-256 mismatch', (string) $advisoryHit['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testPhp86FailsClosedOnStructurallyValidEmptyEvidence(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-empty-');
        self::assertIsString($tmp);

        try {
            $empty = json_encode([
                'reviewed_on' => '2026-12-05',
                'php_version' => '8.6.1',
                'release_date' => '2026-12-17',
                'advisory_count' => 0,
                'range_count' => 0,
                'advisories' => [],
            ], JSON_THROW_ON_ERROR);
            file_put_contents($tmp, $empty);

            $result = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($result['ok'], 'A structurally valid empty evidence file must be rejected.');
            self::assertStringContainsString('SHA-256 mismatch', (string) $result['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testPhp86FailsClosedWhenAdvisoryDeletedAndCountersReconciled(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-trunc-');
        self::assertIsString($tmp);

        try {
            $raw = file_get_contents($this->repoRoot . '/docs/verification/php-8.6-security.json');
            self::assertIsString($raw);
            /** @var array{advisories: list<array{ranges: list<string>}>, advisory_count: int, range_count: int} $data */
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            $removed = array_pop($data['advisories']);
            self::assertIsArray($removed);
            $data['advisory_count'] = count($data['advisories']);
            $data['range_count'] -= count($removed['ranges']);

            file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR));

            $result = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($result['ok'], 'Deleting an advisory and reconciling counts must be rejected.');
            self::assertStringContainsString('SHA-256 mismatch', (string) $result['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testPhp86FailsClosedWhenEvidenceVersionSubstitutedTo862(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-sub-');
        self::assertIsString($tmp);

        try {
            $raw = file_get_contents($this->repoRoot . '/docs/verification/php-8.6-security.json');
            self::assertIsString($raw);
            $substituted = str_replace('"php_version": "8.6.1"', '"php_version": "8.6.2"', $raw);
            self::assertNotSame($raw, $substituted);
            file_put_contents($tmp, $substituted);

            $result = $this->guard->evaluate('8.6.2', 80602, $this->repoRoot, $tmp);
            self::assertFalse($result['ok'], 'Substituting php_version to 8.6.2 in the evidence file must be rejected.');
            self::assertStringContainsString('8.6.1', (string) $result['error']);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string, array{string, string, ?bool}> */
    public static function advisoryRanges(): array
    {
        return [
            'fixed in the installed patch (excluded)' => ['>= 8.6.0, < 8.6.1', '8.6.1', false],
            'open upper bound fixed before installed' => ['< 8.6.1', '8.6.1', false],
            'installed patch inside the range' => ['>= 8.6.0, < 8.6.1', '8.6.0', true],
            'inclusive upper bound hits installed' => ['<=8.6.1', '8.6.1', true],
            'single lower bound' => ['>= 8.6.0', '8.6.1', true],
            'other branch range' => ['>= 8.5.0, < 8.5.14', '8.6.1', false],
            'wide range covering without naming 8.6' => ['< 9.0.0', '8.6.1', true],
            'wide bounded range covering without naming 8.6' => ['>= 8.0.0, < 9.0.0', '8.6.1', true],
            'excluding comparator followed by a malformed term' => ['>= 9.0.0, invalid', '8.6.1', null],
            'malformed term before an excluding comparator' => ['invalid, >= 9.0.0', '8.6.1', null],
            'historical older range' => ['<=8.0.27', '8.6.1', false],
            'historical older bounded range' => ['>=8.1.0, <=8.1.15', '8.6.1', false],
            'historical interval list excludes the patch' => ['7.3.27 - 7.3.33, 8.3.0 - 8.3.7', '8.6.1', false],
            'historical interval list includes a version' => ['7.3.27 - 7.3.33, 8.3.0 - 8.3.7', '8.3.5', true],
            'historical interval upper bound is inclusive' => ['8.6.0 - 8.6.1', '8.6.1', true],
            'mixed interval and comparator grammar is ambiguous' => ['7.3.27 - 7.3.33, < 8.0', '8.6.1', null],
            'empty range' => ['', '8.6.1', null],
            'unparsable range fails closed' => ['affects 8.6 somehow', '8.6.1', null],
            'unparsable operator' => ['~> 8.6', '8.6.1', null],
        ];
    }

    #[DataProvider('advisoryRanges')]
    public function testAdvisoryRangesAreEvaluatedAgainstTheExactInstalledPatch(string $range, string $version, ?bool $expected): void
    {
        self::assertSame($expected, PhpSecurityFloorGuard::rangeCoversVersion($range, $version));
    }

    /** @return array<string, array{list<array{ghsa_id: string, ranges: list<string>}>, ?string}> */
    public static function advisorySets(): array
    {
        return [
            'wide range not naming 8.6 affects the patch' => [[['ghsa_id' => 'GHSA-wide', 'ranges' => ['< 9.0.0']]], 'GHSA-wide'],
            'bounded wide range affects the patch' => [[['ghsa_id' => 'GHSA-bounded', 'ranges' => ['>= 8.0.0, < 9.0.0']]], 'GHSA-bounded'],
            'malformed trailing term after excluding comparator' => [[['ghsa_id' => 'GHSA-bad', 'ranges' => ['>= 9.0.0, invalid']]], 'GHSA-bad'],
            'fixed before the patch and older ranges are irrelevant' => [[['ghsa_id' => 'GHSA-ok', 'ranges' => ['< 8.6.1', '<=8.0.27', '>=8.1.0, <=8.1.15', '< 8.2.37']]], null],
        ];
    }

    /**
     * @param list<array{ghsa_id: string, ranges: list<string>}> $advisories
     */
    #[DataProvider('advisorySets')]
    public function testAnAdvisoryIsRelevantByRangeSemanticsNotByTextualPresenceOf86(array $advisories, ?string $expectedGhsa): void
    {
        $found = PhpSecurityFloorGuard::findAffectingAdvisory($advisories, '8.6.1');

        self::assertSame($expectedGhsa, $found['ghsa_id'] ?? null);
    }

    public function testEveryRangeOfTheImportedEvidenceParsesAndNoneCoversTheReviewedPatch(): void
    {
        $raw = file_get_contents($this->repoRoot . '/docs/verification/php-8.6-security.json');
        self::assertIsString($raw);
        /** @var array{php_version: string, advisories: list<array{ghsa_id: string, ranges: list<string>}>} $data */
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        foreach ($data['advisories'] as $advisory) {
            foreach ($advisory['ranges'] as $range) {
                self::assertFalse(PhpSecurityFloorGuard::rangeCoversVersion($range, $data['php_version']), $advisory['ghsa_id'] . ' ' . $range);
            }
        }
        self::assertNull(PhpSecurityFloorGuard::findAffectingAdvisory($data['advisories'], $data['php_version']));
    }

    public function testEveryAdvisoryNamingPhp86IsFixedBeforeTheReviewedPatch(): void
    {
        $raw = file_get_contents($this->repoRoot . '/docs/verification/php-8.6-security.json');
        self::assertIsString($raw);
        /** @var array{php_version: string, advisories: list<array{ghsa_id: string, ranges: list<string>}>} $data */
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $naming86 = 0;
        foreach ($data['advisories'] as $advisory) {
            foreach ($advisory['ranges'] as $range) {
                if (str_contains($range, '8.6')) {
                    $naming86++;
                    self::assertFalse(PhpSecurityFloorGuard::rangeCoversVersion($range, $data['php_version']), $advisory['ghsa_id'] . ' ' . $range);
                }
            }
        }
        self::assertGreaterThan(0, $naming86, 'The evidence must record the advisories fixed in the reviewed patch.');
    }

    public function testCliScriptRunsWithoutVendorAndPassesOnQualifiedInterpreter(): void
    {
        $fixture = sys_get_temp_dir() . '/maatify-php-floor-vendorless-' . bin2hex(random_bytes(6));
        $files = [
            'scripts/verify-php-floor.php',
            'scripts/lib/PhpSecurityFloorGuard.php',
            'docs/php-engineering-standards/STANDARDS_MANIFEST.md',
            'docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md',
            'docs/verification/php-8.6-security.json',
        ];

        try {
            foreach ($files as $relative) {
                $target = $fixture . '/' . $relative;
                $dir = dirname($target);
                if (!is_dir($dir)) {
                    mkdir($dir, 0777, true);
                }
                self::assertTrue(copy($this->repoRoot . '/' . $relative, $target), 'Failed to copy ' . $relative);
            }

            self::assertDirectoryDoesNotExist($fixture . '/vendor');
            self::assertFileDoesNotExist($fixture . '/composer.json');

            $result = ProcessRunner::run([PHP_BINARY, $fixture . '/scripts/verify-php-floor.php'], $fixture, []);

            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertStringContainsString('Installed PHP ' . PHP_VERSION, $result['stdout']);
            self::assertStringContainsString('std-php-runtime-security 1.0.0', $result['stdout']);
            self::assertStringContainsString('8e44983ec6bdb63f53769f79ce137a1c530cad61', $result['stdout']);
            self::assertStringContainsString('Outcome: PASS', $result['stdout']);
        } finally {
            self::removeDirectory($fixture);
        }
    }

    private static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo) {
                if ($entry->isDir()) {
                    @rmdir($entry->getPathname());
                } else {
                    @unlink($entry->getPathname());
                }
            }
        }
        @rmdir($path);
    }
}
