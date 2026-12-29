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

    /** The published release candidate these documents describe: the first release section of the changelog. */
    private static function target(): string
    {
        self::assertSame(1, preg_match('/^## \[(\d+\.\d+\.\d+-rc\.\d+)\] - \d{4}-\d{2}-\d{2}$/m', self::read('CHANGELOG.md'), $match), 'The changelog has a dated section for one release candidate.');

        return $match[1] ?? '';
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
    }

    /**
     * The README of a published release candidate with no Stable release (Library Presentation Standard 8.1 B and
     * 8.3): the state is Release Candidate, the version is the exact published one and is not called the latest, and
     * the second row shows the distribution channel and its downloads.
     */
    public function testTheReadmeBadgesAreTheOnesOfAPublishedReleaseCandidateInTheCanonicalRows(): void
    {
        $readme = self::read('README.md');
        $manifest = json_decode(self::read('composer.json'), true);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['require']);
        self::assertIsString($manifest['require']['php']);
        self::assertIsString($manifest['license']);
        self::assertIsArray($manifest['scripts']);
        self::assertIsString($manifest['scripts']['analyse']);
        self::assertStringContainsString('--level=max', $manifest['scripts']['analyse'], 'The PHPStan badge states the level that runs.');

        $badge = static fn(string $label, string $value, string $color, string $link): string => sprintf(
            '(https://img.shields.io/badge/%s-%s-%s)](%s)',
            str_replace(' ', '_', $label),
            str_replace(' ', '_', str_replace('-', '--', $value)),
            $color,
            $link,
        );
        $packagist = 'https://packagist.org/packages/maatify/php-verification';
        $release = 'https://github.com/Maatify-ltd/php-verification/releases/tag/v' . self::target();
        $downloads = static fn(string $period): string => sprintf('(https://img.shields.io/packagist/%s/maatify/php-verification)](%s)', $period, $packagist);
        $rows = [
            [
                $badge('Status', 'Release Candidate', 'blue', '#release-status'),
                $badge('Version', self::target(), 'blue', $release),
                $badge('PHP', rawurlencode($manifest['require']['php']), '8892BF', 'composer.json'),
                $badge('License', ucfirst($manifest['license']), 'green', 'LICENSE'),
                $badge('PHPStan', 'Level Max', 'brightgreen', '#quality-status'),
            ],
            [
                $badge('Packagist', 'Distribution', 'blue', $packagist),
                $downloads('dm'),
                $downloads('dt'),
                $badge('Maatify', 'Ecosystem', 'blueviolet', 'https://github.com/Maatify-ltd'),
            ],
            [
                $badge('Docs', 'Usage Guide', 'blue', 'docs/guides/USAGE_GUIDE.md'),
                $badge('Docs', 'Examples', 'blue', 'examples/'),
                $badge('Docs', 'Package Reference', 'blue', 'VERIFICATION_PACKAGE_REFERENCE.md'),
                $badge('Docs', 'Changelog', 'blue', 'CHANGELOG.md'),
                $badge('Docs', 'Security Policy', 'blue', 'SECURITY.md'),
                $badge('Docs', 'Contributing Guide', 'blue', 'CONTRIBUTING.md'),
            ],
        ];
        $actual = [];

        foreach (explode("\n\n", $readme) as $block) {
            if (str_starts_with($block, '[![')) {
                $actual[] = array_map(static fn(string $line): string => (string) preg_replace('/^\[!\[[^\]]+\]/', '', $line), explode("\n", $block));
            }
        }

        self::assertSame($rows, $actual);
        self::assertSame(15, substr_count($readme, 'img.shields.io'), 'No badge outside the rows.');

        foreach (['Release Status', 'Quality Status'] as $section) {
            self::assertMatchesRegularExpression('/^## ' . $section . '$/m', $readme, 'A badge links to this section.');
        }
    }

    public function testTheDocumentsStateThatTheExactReleaseCandidateIsPublished(): void
    {
        $target = self::target();
        $readme = self::read('README.md');

        self::assertSame(1, preg_match_all('/^composer require maatify\/php-verification:' . preg_quote($target, '/') . '$/m', $readme));
        self::assertSame(1, substr_count($readme, 'composer require'), 'The exact version is the only installation target.');
        self::assertStringContainsString("\nRelease Candidate [`$target`](https://github.com/Maatify-ltd/php-verification/releases/tag/v$target) is published on [Packagist]", $readme);
        self::assertStringContainsString("\nRelease Candidate `$target` of `maatify/php-verification` is published. No Stable release line is supported", self::read('SECURITY.md'));
        self::assertStringContainsString('Published on [Packagist](https://packagist.org/packages/maatify/php-verification)', self::read('VERIFICATION_PACKAGE_REFERENCE.md'));

        foreach (['README.md', 'SECURITY.md', 'VERIFICATION_PACKAGE_REFERENCE.md'] as $file) {
            self::assertDoesNotMatchRegularExpression('/\bunpublished\b|at qualification|resolves only after/i', self::read($file), $file . ' describes the state before the publication.');
        }

        foreach (['README.md', 'SECURITY.md', 'VERIFICATION_PACKAGE_REFERENCE.md', 'CHANGELOG.md', 'llms.txt', 'docs/guides/USAGE_GUIDE.md'] as $file) {
            preg_match_all('/\b\d+\.\d+\.\d+-[a-z]+\.\d+\b/', self::read($file), $versions);
            self::assertSame([], array_values(array_diff($versions[0], [$target])), $file . ' names another pre-release.');
            self::assertDoesNotMatchRegularExpression('/\bunreleased\b(?! flow)/i', self::read($file), $file . ' describes the state before the preparation.');
        }
    }

    public function testEveryLocalLinkInTheReadmeGuideAndReferenceResolvesAndEveryAnchorExists(): void
    {
        foreach (['README.md', 'docs/guides/USAGE_GUIDE.md', 'VERIFICATION_PACKAGE_REFERENCE.md', 'CHANGELOG.md', 'SECURITY.md', 'CONTRIBUTING.md', 'schema/README.md', 'llms.txt'] as $file) {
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

    public function testTheChangelogDatesThePublishedReleaseAndLinksItsTag(): void
    {
        $changelog = self::read('CHANGELOG.md');
        $target = self::target();
        preg_match_all('/^## .*$/m', $changelog, $sections);

        self::assertCount(1, $sections[0], 'One release is published and every listed change belongs to it.');
        self::assertStringStartsWith("## [$target] - ", $sections[0][0]);
        self::assertStringEndsWith("\n\n[$target]: https://github.com/Maatify-ltd/php-verification/releases/tag/v$target\n", $changelog);
        self::assertStringNotContainsString('/compare/', $changelog, 'No unallocated change is listed, so there is nothing to compare.');
    }
}
