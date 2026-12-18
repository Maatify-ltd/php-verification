<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling;

/**
 * Vendor-independent PHP runtime security guard (std-php-runtime-security 1.0.0,
 * CI_WORKFLOW_STANDARD 7.1).
 *
 * Verifies the actual interpreter version and PHP_VERSION_ID before Composer
 * installation or package checks run. Enforces:
 * - canonical per-minor security patch floors mapped directly from the locally
 *   pinned `PHP_RUNTIME_SECURITY_STANDARD.md` (8.4.28 and 8.5.13);
 * - exact-patch reviewed official evidence (`docs/verification/php-8.6-security.json`)
 *   for Stable PHP 8.6, which has no canonical floor in the pinned standard;
 * - fail-closed rejection of prereleases, EOL branches, PHP_VERSION/PHP_VERSION_ID
 *   mismatches, versions below floor, unreviewed patches, and missing/invalid evidence.
 *
 * Performs no network access and requires no Composer autoloader.
 */
final class PhpSecurityFloorGuard
{
    /** @var array<string, string> */
    private const CANONICAL_FLOORS = [
        '8.4' => '8.4.28',
        '8.5' => '8.5.13',
    ];

    private const EXPECTED_STANDARD_ID = 'std-php-runtime-security';
    private const EXPECTED_STANDARD_VERSION = '1.0.0';
    private const APPROVED_PHP86_PATCH = '8.6.1';
    private const APPROVED_PHP86_EVIDENCE_SHA256 = '945ac7933e6ccdcefd4b237e173cb261611352229b5793012b53fc151ea20a73';

    /**
     * @return array{ok: bool, lines: list<string>, error: ?string}
     */
    public function evaluate(
        string $phpVersion,
        int $phpVersionId,
        string $repoRoot,
        ?string $php86EvidencePath = null,
    ): array {
        $lines = [
            sprintf('Installed PHP %s (PHP_VERSION_ID %d)', $phpVersion, $phpVersionId),
        ];

        $policy = $this->loadPinnedPolicy($repoRoot);
        if (!$policy['ok']) {
            return $this->fail($lines, $policy['error']);
        }

        $lines[] = sprintf(
            'Security Policy: %s %s (adoption commit %s, standard SHA-256 %s)',
            $policy['standard_id'],
            $policy['standard_version'],
            $policy['adoption_commit'],
            $policy['standard_sha256'],
        );

        if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $phpVersion, $match) !== 1) {
            return $this->fail(
                $lines,
                sprintf(
                    'PHP version "%s" is a prerelease or non-canonical version string and cannot satisfy Stable security qualification.',
                    $phpVersion,
                ),
            );
        }

        $major = (int) $match[1];
        $minor = (int) $match[2];
        $patch = (int) $match[3];
        $expectedVersionId = ($major * 10000) + ($minor * 100) + $patch;

        if ($expectedVersionId !== $phpVersionId) {
            return $this->fail(
                $lines,
                sprintf(
                    'PHP_VERSION "%s" (expected ID %d) does not match PHP_VERSION_ID %d.',
                    $phpVersion,
                    $expectedVersionId,
                    $phpVersionId,
                ),
            );
        }

        $minorKey = $major . '.' . $minor;
        if ($major < 8 || ($major === 8 && $minor < 4)) {
            return $this->fail(
                $lines,
                sprintf('PHP %s is below the package technical minimum PHP 8.4 (unsupported minor).', $phpVersion),
            );
        }

        if (isset($policy['floors'][$minorKey])) {
            $floor = $policy['floors'][$minorKey];
            $lines[] = sprintf(
                'Basis: canonical floor %s for PHP %s (%s %s §2)',
                $floor,
                $minorKey,
                $policy['standard_id'],
                $policy['standard_version'],
            );

            if (version_compare($phpVersion, $floor, '<')) {
                return $this->fail(
                    $lines,
                    sprintf(
                        'Installed PHP %s is below the canonical security patch floor %s for PHP %s.',
                        $phpVersion,
                        $floor,
                        $minorKey,
                    ),
                );
            }

            $lines[] = 'Outcome: PASS (canonical security patch floor satisfied).';

            return ['ok' => true, 'lines' => $lines, 'error' => null];
        }

        if ($minorKey === '8.6') {
            $evidencePath = $php86EvidencePath ?? ($repoRoot . '/docs/verification/php-8.6-security.json');

            return $this->evaluatePhp86Evidence($phpVersion, $evidencePath, $lines);
        }

        return $this->fail(
            $lines,
            sprintf(
                'PHP minor %s has no canonical security floor in %s %s and no reviewed branch security evidence.',
                $minorKey,
                $policy['standard_id'],
                $policy['standard_version'],
            ),
        );
    }

    /**
     * @return array{
     *     ok: true,
     *     standard_id: string,
     *     standard_version: string,
     *     adoption_commit: string,
     *     standard_sha256: string,
     *     floors: array<string, string>
     * }|array{ok: false, error: string}
     */
    private function loadPinnedPolicy(string $repoRoot): array
    {
        $manifestPath = $repoRoot . '/docs/php-engineering-standards/STANDARDS_MANIFEST.md';
        $standardPath = $repoRoot . '/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md';

        if (!is_file($manifestPath)) {
            return ['ok' => false, 'error' => 'Pinned STANDARDS_MANIFEST.md not found at ' . $manifestPath];
        }
        if (!is_file($standardPath)) {
            return ['ok' => false, 'error' => 'Pinned PHP_RUNTIME_SECURITY_STANDARD.md not found at ' . $standardPath];
        }

        $manifest = file_get_contents($manifestPath);
        $standard = file_get_contents($standardPath);
        if (!is_string($manifest) || !is_string($standard)) {
            return ['ok' => false, 'error' => 'Unable to read pinned standards manifest or PHP runtime security standard.'];
        }

        if (preg_match('/\*\*Adoption Commit:\*\*\s+`([0-9a-f]{40})`/', $manifest, $commitMatch) !== 1) {
            return ['ok' => false, 'error' => 'Unable to resolve exact Adoption Commit from STANDARDS_MANIFEST.md.'];
        }

        if (preg_match('/\*\*Standard ID:\*\*\s+`([^`]+)`/', $standard, $idMatch) !== 1) {
            return ['ok' => false, 'error' => 'Unable to resolve Standard ID from PHP_RUNTIME_SECURITY_STANDARD.md.'];
        }

        if (preg_match('/\*\*Standard Version:\*\*\s+`([^`]+)`/', $standard, $versionMatch) !== 1) {
            return ['ok' => false, 'error' => 'Unable to resolve Standard Version from PHP_RUNTIME_SECURITY_STANDARD.md.'];
        }

        if ($idMatch[1] !== self::EXPECTED_STANDARD_ID || $versionMatch[1] !== self::EXPECTED_STANDARD_VERSION) {
            return [
                'ok' => false,
                'error' => sprintf(
                    'Pinned security standard mismatch: expected %s %s, found %s %s.',
                    self::EXPECTED_STANDARD_ID,
                    self::EXPECTED_STANDARD_VERSION,
                    $idMatch[1],
                    $versionMatch[1],
                ),
            ];
        }

        $parsedFloors = [];
        if (preg_match_all('/^\|\s*(\d+\.\d+)\s*\|\s*(\d+\.\d+\.\d+)\s*\|/m', $standard, $floorMatches, PREG_SET_ORDER) > 0) {
            foreach ($floorMatches as $row) {
                $parsedFloors[$row[1]] = $row[2];
            }
        }

        if ($parsedFloors !== self::CANONICAL_FLOORS) {
            return [
                'ok' => false,
                'error' => 'Guard floor mapping does not match the canonical §2 table in pinned PHP_RUNTIME_SECURITY_STANDARD.md.',
            ];
        }

        return [
            'ok' => true,
            'standard_id' => $idMatch[1],
            'standard_version' => $versionMatch[1],
            'adoption_commit' => $commitMatch[1],
            'standard_sha256' => hash('sha256', $standard),
            'floors' => $parsedFloors,
        ];
    }

    /**
     * @param list<string> $lines
     * @return array{ok: bool, lines: list<string>, error: ?string}
     */
    private function evaluatePhp86Evidence(string $phpVersion, string $evidencePath, array $lines): array
    {
        if ($phpVersion !== self::APPROVED_PHP86_PATCH) {
            return $this->fail(
                $lines,
                sprintf(
                    'Installed PHP %s does not match the exact reviewed PHP 8.6 evidence patch %s. Re-verify official php.net advisories before qualifying.',
                    $phpVersion,
                    self::APPROVED_PHP86_PATCH,
                ),
            );
        }

        if (!is_file($evidencePath)) {
            return $this->fail(
                $lines,
                sprintf('Reviewed PHP 8.6 security evidence file is missing: %s', $evidencePath),
            );
        }

        $raw = file_get_contents($evidencePath);
        if (!is_string($raw) || $raw === '') {
            return $this->fail($lines, 'Unable to read reviewed PHP 8.6 security evidence file.');
        }

        $sha256 = hash('sha256', $raw);
        if (!hash_equals(self::APPROVED_PHP86_EVIDENCE_SHA256, $sha256)) {
            return $this->fail(
                $lines,
                sprintf(
                    'Reviewed PHP 8.6 security evidence SHA-256 mismatch: expected %s, got %s.',
                    self::APPROVED_PHP86_EVIDENCE_SHA256,
                    $sha256,
                ),
            );
        }

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->fail($lines, 'Reviewed PHP 8.6 security evidence is invalid JSON: ' . $e->getMessage());
        }

        if (!is_array($data)) {
            return $this->fail($lines, 'Reviewed PHP 8.6 security evidence must decode to a JSON object.');
        }

        $reviewedVersion = $data['php_version'] ?? null;
        $reviewedOn = $data['reviewed_on'] ?? null;
        $releaseDate = $data['release_date'] ?? null;
        $advisoryCount = $data['advisory_count'] ?? null;
        $rangeCount = $data['range_count'] ?? null;
        $advisories = $data['advisories'] ?? null;

        if (
            !is_string($reviewedVersion) || $reviewedVersion === ''
            || !is_string($reviewedOn) || $reviewedOn === ''
            || !is_string($releaseDate) || $releaseDate === ''
            || !is_int($advisoryCount) || $advisoryCount < 0
            || !is_int($rangeCount) || $rangeCount < 0
            || !is_array($advisories)
        ) {
            return $this->fail($lines, 'Reviewed PHP 8.6 security evidence is missing required metadata fields.');
        }

        if ($reviewedVersion !== $phpVersion) {
            return $this->fail(
                $lines,
                sprintf(
                    'Installed PHP %s does not match the exact reviewed PHP 8.6 evidence patch %s (SHA-256 %s). Re-verify official php.net advisories before qualifying.',
                    $phpVersion,
                    $reviewedVersion,
                    $sha256,
                ),
            );
        }

        if (count($advisories) !== $advisoryCount) {
            return $this->fail(
                $lines,
                sprintf(
                    'Reviewed PHP 8.6 security evidence advisory_count (%d) does not match actual advisories entries (%d).',
                    $advisoryCount,
                    count($advisories),
                ),
            );
        }

        $countedRanges = 0;
        foreach ($advisories as $entry) {
            if (!is_array($entry) || !is_string($entry['ghsa_id'] ?? null) || !is_array($entry['ranges'] ?? null)) {
                return $this->fail($lines, 'Reviewed PHP 8.6 security evidence contains a malformed advisory entry.');
            }
            foreach ($entry['ranges'] as $range) {
                if (!is_string($range)) {
                    return $this->fail($lines, 'Reviewed PHP 8.6 security evidence contains a non-string advisory range.');
                }
                $countedRanges++;
            }
        }

        if ($countedRanges !== $rangeCount) {
            return $this->fail(
                $lines,
                sprintf(
                    'Reviewed PHP 8.6 security evidence range_count (%d) does not match actual range entries (%d).',
                    $rangeCount,
                    $countedRanges,
                ),
            );
        }

        // Relevance is decided by range semantics for the exact installed patch, never by
        // the textual presence of a version string; a range that cannot be proven
        // irrelevant (including an unparsable one) stops qualification.
        $affecting = self::findAffectingAdvisory($advisories, $phpVersion);
        if ($affecting !== null) {
            return $this->fail(
                $lines,
                sprintf(
                    'Reviewed PHP 8.6 security evidence advisory %s %s PHP %s via range "%s"; qualification must stop for Lead review.',
                    $affecting['ghsa_id'],
                    $affecting['unparsable'] ? 'has an unparsable range that cannot be proven irrelevant for' : 'affects',
                    $phpVersion,
                    $affecting['range'],
                ),
            );
        }

        $lines[] = sprintf(
            'Basis: reviewed official branch evidence for exact patch %s (reviewed_on %s, release_date %s, %d advisories / %d ranges, SHA-256 %s)',
            $reviewedVersion,
            $reviewedOn,
            $releaseDate,
            $advisoryCount,
            $rangeCount,
            $sha256,
        );
        $lines[] = 'Outcome: PASS (reviewed official PHP 8.6 branch evidence satisfied).';

        return ['ok' => true, 'lines' => $lines, 'error' => null];
    }

    /**
     * Evaluates a GitHub advisory range (comma-separated comparator terms such as
     * ">= 8.6.0, < 8.6.1" or "<=8.2.2", or the historical inclusive-interval list form
     * "7.3.27 - 7.3.33, 7.4.15 - 7.4.33") against an exact version. The whole range is
     * syntax-validated first, so a malformed term is never hidden behind an excluding one.
     *
     * @return bool|null true when the version is inside the range, false when outside,
     *                   null when any part of the range cannot be parsed (fail closed)
     */
    public static function rangeCoversVersion(string $range, string $version): ?bool
    {
        $versionPattern = '(\d+(?:\.\d+){0,2})';
        $comparators = [];
        $intervals = [];
        foreach (explode(',', $range) as $term) {
            if (preg_match('/^\s*(<=|>=|<|>|=)?\s*' . $versionPattern . '\s*$/', $term, $m) === 1) {
                $comparators[] = [$m[1] === '' || $m[1] === '=' ? '==' : $m[1], $m[2]];
            } elseif (preg_match('/^\s*' . $versionPattern . '\s+-\s+' . $versionPattern . '\s*$/', $term, $m) === 1) {
                $intervals[] = [$m[1], $m[2]];
            } else {
                return null;
            }
        }
        if ($comparators !== [] && $intervals !== []) {
            return null; // mixed grammars are ambiguous
        }

        if ($intervals !== []) {
            // Historical list form "A - B, C - D": inclusive intervals, any of which may match.
            foreach ($intervals as [$low, $high]) {
                if (version_compare($version, $low, '>=') && version_compare($version, $high, '<=')) {
                    return true;
                }
            }

            return false;
        }

        // Comparator form: every comparator must hold (AND).
        foreach ($comparators as [$operator, $bound]) {
            if (!version_compare($version, $bound, $operator)) {
                return false;
            }
        }

        return true;
    }

    /**
     * First advisory with a range that covers the exact version or cannot be proven
     * irrelevant (unparsable), or null when every range is provably irrelevant.
     *
     * @param array<mixed> $advisories
     * @return array{ghsa_id: string, range: string, unparsable: bool}|null
     */
    public static function findAffectingAdvisory(array $advisories, string $version): ?array
    {
        foreach ($advisories as $advisory) {
            if (!is_array($advisory) || !is_string($advisory['ghsa_id'] ?? null) || !is_array($advisory['ranges'] ?? null)) {
                return ['ghsa_id' => 'malformed-entry', 'range' => '', 'unparsable' => true];
            }
            foreach ($advisory['ranges'] as $range) {
                $covers = is_string($range) ? self::rangeCoversVersion($range, $version) : null;
                if ($covers !== false) {
                    return ['ghsa_id' => $advisory['ghsa_id'], 'range' => is_string($range) ? $range : '', 'unparsable' => $covers === null];
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $lines
     * @return array{ok: false, lines: list<string>, error: string}
     */
    private function fail(array $lines, string $error): array
    {
        $lines[] = 'Outcome: FAIL (' . $error . ')';

        return ['ok' => false, 'lines' => $lines, 'error' => $error];
    }
}
