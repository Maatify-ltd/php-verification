<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/**
 * Mechanical validation of the locally recorded standards adoption and decision records:
 * the manifest agrees with the pinned files, every relative link inside the pinned set
 * resolves, and the decision index lists every decision record.
 */
final class StandardsAdoptionTest extends TestCase
{
    private const STANDARDS_ROOT = 'docs/php-engineering-standards';
    private const DECISIONS_ROOT = 'docs/decisions';

    public function testEveryResolvedStandardIsPinnedAtTheVersionTheManifestRecords(): void
    {
        $rows = self::tableRows(self::manifest(), 'Resolved Applicable Standards Set');

        self::assertCount(12, $rows);
        foreach ($rows as $row) {
            $id = trim($row[0], '` ');
            $version = trim($row[1], '` ');
            $path = self::linkTarget($row[2]);

            $content = self::read(self::STANDARDS_ROOT . '/' . $path);
            self::assertStringContainsString('**Standard ID:** `' . $id . '`', $content, $path);
            self::assertStringContainsString('**Standard Version:** `' . $version . '`', $content, $path);
        }
    }

    public function testTheControlSetIsPinnedAtTheRecordedVersions(): void
    {
        preg_match_all('/^- \[[^\]]+\]\(([^)]+)\) — `([a-z-]+)` `(\d+\.\d+\.\d+)`$/m', self::manifest(), $matches, PREG_SET_ORDER);

        self::assertCount(3, $matches);
        foreach ($matches as [, $path, $id, $version]) {
            $content = self::read(self::STANDARDS_ROOT . '/' . $path);
            $label = str_contains($path, 'profiles/') ? 'Profile' : 'Standard';
            self::assertStringContainsString('**' . $label . ' ID:** `' . $id . '`', $content, $path);
            self::assertStringContainsString('**' . $label . ' Version:** `' . $version . '`', $content, $path);
        }
    }

    public function testTheManifestRecordsAnExactAdoptionCommitAndNoFloatingReference(): void
    {
        self::assertMatchesRegularExpression('/\*\*Adoption Commit:\*\* `[0-9a-f]{40}`/', self::manifest());
        self::assertStringNotContainsString('`main`', self::manifest());
    }

    public function testEveryRelativeLinkOfThePinnedSetResolvesExceptTheDocumentedNonFindings(): void
    {
        $unresolved = [];
        foreach (self::markdownFiles(self::STANDARDS_ROOT . '/standards') as $file) {
            preg_match_all('/\]\(([^)#\s]+)(?:#[^)]*)?\)/', self::read($file), $links);
            foreach ($links[1] as $link) {
                if (preg_match('/^[a-z]+:/', $link) === 1) {
                    continue;
                }
                if (!file_exists(dirname(self::absolute($file)) . '/' . $link)) {
                    $unresolved[] = substr($file, strlen(self::STANDARDS_ROOT) + 1) . ' -> ' . $link;
                }
            }
        }
        $unresolved = array_values(array_unique($unresolved));
        sort($unresolved);

        $documentedNonFindings = [
            'standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md -> docs/decisions/reservation-revision.md',
            'standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md -> docs/decisions/snapshot-cursor.md',
            'standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md -> docs/releases/1.4.0.md',
            'standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md -> docs/reservation-revision.md',
            'standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md -> docs/snapshot-cursor.md',
            'standards/packages/LIBRARY_PRESENTATION_STANDARD.md -> CHANGELOG.md',
            'standards/packages/LIBRARY_PRESENTATION_STANDARD.md -> LICENSE',
            'standards/packages/LIBRARY_PRESENTATION_STANDARD.md -> README.md',
            'standards/packages/LIBRARY_PRESENTATION_STANDARD.md -> composer.json',
            'standards/packages/LIBRARY_PRESENTATION_STANDARD.md -> {DISTRIBUTION_URL}',
            'standards/packages/LIBRARY_PRESENTATION_STANDARD.md -> {REPOSITORY_URL}',
            'standards/profiles/COMPOSER_PACKAGE_PROFILE.md -> ../integrations/EXTERNAL_PROVIDER_VERIFICATION_STANDARD.md',
        ];

        self::assertSame(
            $documentedNonFindings,
            $unresolved,
            'Only the non-findings documented in the manifest may be unresolved.',
        );
    }

    public function testPinnedOperationalAssetsExistAndMatchRecordedSha256Hashes(): void
    {
        $rows = self::tableRows(self::manifest(), 'Pinned Operational Assets Set');

        self::assertCount(23, $rows);
        foreach ($rows as $row) {
            self::assertCount(4, $row);
            $kind = trim($row[0], '` ');
            $localPath = trim($row[2], '` ');
            $sha256 = trim($row[3], '` ');

            self::assertContains($kind, ['skill', 'provider-adapter', 'deterministic-helper'], $localPath);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $sha256, $localPath);
            self::assertSame($sha256, hash('sha256', self::read($localPath)), $localPath);
        }
    }

    public function testTheDecisionIndexListsEveryDecisionRecordAsActiveWithTheMatchingId(): void
    {
        $index = self::read(self::DECISIONS_ROOT . '/DECISIONS_INDEX.md');
        $records = glob(self::absolute(self::DECISIONS_ROOT) . '/DEC-*.md');
        self::assertIsArray($records);
        self::assertNotEmpty($records);

        foreach ($records as $record) {
            $name = basename($record);
            self::assertMatchesRegularExpression('/^DEC-\d{3}-[a-z0-9-]+\.md$/', $name);
            self::assertStringContainsString('(' . $name . ')', $index, $name . ' is not in the index');

            $id = substr($name, 0, 7);
            $content = (string) file_get_contents($record);
            self::assertStringContainsString('- **Decision ID:** `' . $id . '`', $content, $name);
            self::assertStringContainsString('- **Status:** `ACTIVE`', $content, $name);
            foreach (['## Context', '## Decision', '## Rationale', '### Owner-Approved Source Text (Arabic Original)', '### English Translation', '### Owner Confirmation', '## Consequences', '## Boundaries & Non-Goals'] as $section) {
                self::assertStringContainsString($section, $content, $name . ' lacks ' . $section);
            }
            self::assertMatchesRegularExpression('/^\| ' . $id . ' \| .* \| ACTIVE \| /m', $index, $id . ' row');
        }
    }

    public function testDecisionRecordsHaveNoPlaceholderOwnersAndDeclareNoConflictThatComposerLacks(): void
    {
        $composer = json_decode(self::read('composer.json'), true);
        self::assertIsArray($composer);
        $declaresConflict = isset($composer['conflict']);
        $index = self::read(self::DECISIONS_ROOT . '/DECISIONS_INDEX.md');
        self::assertStringNotContainsString('when created', $index);
        self::assertStringContainsString('## Identifier Namespace', $index);

        foreach (glob(self::absolute(self::DECISIONS_ROOT) . '/DEC-*.md') ?: [] as $record) {
            $content = (string) file_get_contents($record);
            self::assertStringNotContainsString('when created', $content, basename($record));
            if (!$declaresConflict) {
                self::assertDoesNotMatchRegularExpression('/`conflict` is declared/', $content, basename($record));
            }
        }
    }

    private static function manifest(): string
    {
        return self::read(self::STANDARDS_ROOT . '/STANDARDS_MANIFEST.md');
    }

    private static function absolute(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private static function read(string $relative): string
    {
        $content = file_get_contents(self::absolute($relative));
        self::assertIsString($content, 'Cannot read ' . $relative);

        return $content;
    }

    /** @return list<string> */
    private static function markdownFiles(string $relativeDir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::absolute($relativeDir), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'md') {
                $files[] = substr($file->getPathname(), strlen(self::absolute('')));
            }
        }

        return $files;
    }

    /**
     * @return list<list<string>> cells of every data row of the first table under the given heading
     */
    private static function tableRows(string $markdown, string $heading): array
    {
        $section = explode('## ' . $heading, $markdown, 2)[1] ?? '';
        $rows = [];
        foreach (explode("\n", $section) as $line) {
            if (str_starts_with($line, '## ') && $rows !== []) {
                break;
            }
            if (!str_starts_with($line, '|') || str_contains($line, '---')) {
                continue;
            }
            $cells = array_map('trim', explode('|', trim($line, '| ')));
            if ($cells[0] === 'Standard ID' || $cells[0] === 'Kind') {
                continue;
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    private static function linkTarget(string $cell): string
    {
        if (preg_match('/\]\(([^)]+)\)/', $cell, $match) !== 1) {
            self::fail('No link in table cell: ' . $cell);
        }

        return $match[1];
    }
}
