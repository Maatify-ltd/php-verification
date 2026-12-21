<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/**
 * The consumer-facing presentation of gate G7: the structure and the accuracy of README.md, llms.txt, the Usage Guide
 * and examples/, against the actual files, so none of them can drift into a stale link or an unproven claim.
 */
final class LibraryPresentationTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function read(string $path): string
    {
        $content = file_get_contents(self::root() . '/' . $path);

        return $content === false ? '' : $content;
    }

    /** @return list<string> Relative targets of every Markdown link, anchors and URLs removed. */
    private static function localLinks(string $markdown, string $from): array
    {
        preg_match_all('/\]\(([^)\s]+)\)/', $markdown, $matches);
        $links = [];

        foreach ($matches[1] as $target) {
            if (preg_match('~^[a-z]+://|^mailto:|^#~i', $target) === 1) {
                continue;
            }

            $path = explode('#', $target, 2)[0];
            $links[] = $path === '' ? $from : $path;
        }

        return $links;
    }

    public function testLlmsTxtHasTheRequiredShapeAndEveryLinkResolves(): void
    {
        $llms = self::read('llms.txt');
        $lines = explode("\n", trim($llms));

        self::assertSame(1, preg_match_all('/^# /m', $llms), 'Exactly one H1.');
        self::assertStringStartsWith('# maatify/php-verification', $lines[0]);
        self::assertStringStartsWith('> ', $lines[2], 'A blockquote summary follows the H1.');
        self::assertStringContainsString('not a supported contract just because they are visible', $llms, 'The consumer/contributor boundary is explicit.');
        self::assertLessThan(60, count($lines), 'It is a map, not the documentation.');

        $firstSection = array_search(true, array_map(static fn(string $line): bool => str_starts_with($line, '## '), $lines), true);
        self::assertIsInt($firstSection);
        self::assertSame(0, count(array_filter(array_slice($lines, 0, $firstSection), static fn(string $line): bool => str_starts_with($line, '#') && !str_starts_with($line, '# '))), 'No heading before the link sections.');

        foreach (self::localLinks($llms, 'llms.txt') as $path) {
            self::assertFileExists(self::root() . '/' . $path, 'llms.txt links to a missing path: ' . $path);
            self::assertDoesNotMatchRegularExpression('~^(src|tests|AGENTS\.md|docs/php-engineering-standards|\.agents|\.claude)~', $path, 'Primary consumer navigation must not point at contributor material: ' . $path);
        }

        foreach (['README.md', 'VERIFICATION_PACKAGE_REFERENCE.md', 'docs/guides/USAGE_GUIDE.md', 'examples/'] as $required) {
            self::assertContains($required, self::localLinks($llms, 'llms.txt'), $required);
        }

        self::assertFileDoesNotExist(self::root() . '/llms-full.txt');
    }

    public function testTheReadmeCarriesTheRequiredSectionsAndTheCanonicalBlocks(): void
    {
        $readme = self::read('README.md');

        foreach (['Package Summary', 'Key Features', 'Requirements', 'Installation', 'Quick Usage', 'Public Runtime API', 'Documentation', 'Quality Status', 'License'] as $section) {
            self::assertMatchesRegularExpression('/^## ' . preg_quote($section, '/') . '$/m', $readme, $section);
        }

        self::assertStringContainsString("## Author\n\nEngineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>\nBackend Lead & Technical Architect<br>\n[https://www.maatify.dev](https://www.maatify.dev)", $readme);
        self::assertStringEndsWith("---\n\n<div align=\"center\">\n\n[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)\n\n</div>\n", $readme, 'The canonical footer is the last element.');
        self::assertSame(1, preg_match_all('/^# /m', $readme), 'One logical H1, inside the header block.');
        self::assertStringNotContainsString('for-the-badge', $readme);
        self::assertStringContainsString('Status-Development', $readme, 'An unpublished package shows the Development state.');
        self::assertDoesNotMatchRegularExpression('~packagist|Latest Version|Stable|downloads~i', (string) preg_replace(['/Unreleased.*?\n/', '/--prefer-stable/'], '', $readme), 'No published-state badge or claim.');
        self::assertDoesNotMatchRegularExpression('/composer require/', $readme, 'No install command for an unpublished package.');
    }

    public function testEveryLocalLinkInTheReadmeGuideAndReferenceResolvesAndEveryAnchorExists(): void
    {
        foreach (['README.md', 'docs/guides/USAGE_GUIDE.md', 'VERIFICATION_PACKAGE_REFERENCE.md', 'CHANGELOG.md', 'CONTRIBUTING.md', 'schema/README.md', 'llms.txt'] as $file) {
            foreach (self::localLinks(self::read($file), $file) as $path) {
                self::assertFileExists(dirname(self::root() . '/' . $file) . '/' . $path, $file . ' links to a missing path: ' . $path);
            }
        }

        $reference = self::read('VERIFICATION_PACKAGE_REFERENCE.md');
        preg_match_all('/^#{2,3} (.+)$/m', $reference, $headings);
        $anchors = array_map(static fn(string $h): string => trim((string) preg_replace('/-+/', '-', (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($h))), '-'), $headings[1]);

        foreach (['README.md', 'docs/guides/USAGE_GUIDE.md'] as $file) {
            preg_match_all('/VERIFICATION_PACKAGE_REFERENCE\.md#([a-z0-9-]+)/', self::read($file), $matches);

            foreach ($matches[1] as $anchor) {
                self::assertContains($anchor, $anchors, $file . ' links to a Reference section that does not exist: ' . $anchor);
            }
        }
    }

    public function testTheUsageGuideCapabilityMapNamesRealExamplesAndEveryExampleIsMapped(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');
        $onDisk = array_map('basename', glob(self::root() . '/examples/[0-9]*.php') ?: []);
        sort($onDisk);

        self::assertNotSame([], $onDisk);

        foreach ($onDisk as $example) {
            self::assertStringContainsString('examples/' . $example, $guide, $example . ' is not in the capability map.');
            self::assertStringContainsString('Input', (string) file_get_contents(self::root() . '/examples/' . $example), $example . ' states Input, Public call, Result, Boundary.');
        }

        foreach (['Fit', 'Requirements', 'Capability map'] as $heading) {
            self::assertMatchesRegularExpression('/^## ' . $heading . '$/m', $guide, $heading);
        }

        self::assertGreaterThan(strpos($guide, '## Fit'), strpos($guide, '## Capability map'), 'Fit and boundaries come before the long walkthroughs.');
        foreach (['**Input**', '**Public call**', '**Result**', '**Boundary**'] as $step) {
            self::assertGreaterThanOrEqual(4, substr_count($guide, $step), 'Each walkthrough states ' . $step . '.');
        }
    }

    /** F11-R1-03: the security and neutrality statements stay scoped to what the tests prove. */
    public function testNoDocumentMakesACategoricalConstantTimeOrIndistinguishabilityClaim(): void
    {
        foreach (['README.md', 'VERIFICATION_PACKAGE_REFERENCE.md', 'docs/guides/USAGE_GUIDE.md', 'llms.txt'] as $file) {
            $text = self::read($file);

            foreach ([
                '/comparisons? (is|are) (compared )?(in )?constant[- ]time/i',
                '/(is|are) compared in constant time/i',
                '/are indistinguishable to the consumer/i',
                '/is not distinguishable from outside/i',
                '/keeps no trace of which one has a code/i',
                '/constant[- ]time (request|response|verification)/i',
            ] as $pattern) {
                self::assertDoesNotMatchRegularExpression($pattern, $text, $file . ' makes an unscoped claim: ' . $pattern);
            }
        }

        self::assertStringContainsString('not a guarantee about the timing of a whole request', self::read('README.md'));
        self::assertStringContainsString("the Host's to keep neutral", self::read('README.md'));
    }

    public function testTheChangelogIsKeepAChangelogWithoutADatedOrTaggedUnpublishedRelease(): void
    {
        $changelog = self::read('CHANGELOG.md');

        self::assertMatchesRegularExpression('/^## \[Unreleased\]$/m', $changelog);
        self::assertDoesNotMatchRegularExpression('/^## \[\d+\.\d+\.\d+/m', $changelog, 'No release section exists before a release.');
        self::assertDoesNotMatchRegularExpression('~/releases/tag/~', $changelog);
    }
}
