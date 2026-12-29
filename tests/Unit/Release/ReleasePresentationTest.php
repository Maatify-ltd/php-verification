<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Release;

use Maatify\Verification\Tooling\Release\ReleasePresentation;
use Maatify\Verification\Tooling\Release\ReleaseTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each defect of the release documents fails the obligation that owns it, and no other. */
final class ReleasePresentationTest extends TestCase
{
    /**
     * @param array<string, string> $changes
     * @return list<string> The failed obligations.
     */
    private static function failed(array $changes, string $target = ReleaseFixture::TARGET): array
    {
        return array_keys(array_filter(ReleasePresentation::problems(ReleaseTarget::parse($target), [...ReleaseFixture::soundFiles(), ...$changes])));
    }

    public function testASoundReleasePasses(): void
    {
        self::assertSame([], self::failed([]));
        self::assertSame([], self::failed(['CHANGELOG.md' => "## [1.0.0-rc.1]\n"]), '`[Unreleased]` may be left out.');
        self::assertSame([], self::failed(['CHANGELOG.md' => "## [1.0.0-rc.1]\n\n## [0.9.0] - 2026-01-01\n"]), 'An older release keeps its date.');
    }

    public function testTheDocumentsOfOneVersionDoNotPassForAnother(): void
    {
        foreach (['1.0.0', '1.0.0-rc.2'] as $other) {
            self::assertSame(['RP-CL-STRUCT', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'], self::failed([], $other), $other);
        }
    }

    /** @return array<string, array{string, string, string}> Obligation, file, contents. */
    public static function defects(): array
    {
        $readme = ReleaseFixture::soundFiles()['README.md'];
        $identity = 'This release artifact targets Release Candidate `1.0.0-rc.1`.';
        $install = 'composer require maatify/php-verification:1.0.0-rc.1';

        return [
            'manifest is not JSON' => ['RP-MANIFEST', 'composer.json', '{'],
            'manifest of another package' => ['RP-MANIFEST', 'composer.json', ReleaseFixture::manifest(['name' => 'maatify/other'])],
            'manifest sets the version' => ['RP-MANIFEST', 'composer.json', ReleaseFixture::manifest(['version' => '1.0.0-rc.1'])],
            'manifest autoloads another path' => ['RP-MANIFEST', 'composer.json', ReleaseFixture::manifest(['autoload' => ['psr-4' => ['Maatify\\Verification\\' => 'lib/']]])],
            'README without the identity' => ['RP-ID-TARGET', 'README.md', str_replace($identity, 'A release candidate.', $readme)],
            'README with the identity twice' => ['RP-ID-TARGET', 'README.md', $readme . $identity . "\n"],
            'README with a range' => ['RP-INSTALL', 'README.md', str_replace($install, 'composer require maatify/php-verification:^1.0', $readme)],
            'README without the condition' => ['RP-INSTALL', 'README.md', str_replace('resolves only after', 'resolves before', $readme)],
            'SECURITY without the lifecycle' => ['RP-SEC-LIFECYCLE', 'SECURITY.md', "# Security\n\n1.0.0-rc.1 is supported.\n"],
            'CHANGELOG without the section' => ['RP-CL-STRUCT', 'CHANGELOG.md', "## [Unreleased]\n\n- First release.\n"],
            'CHANGELOG with a date' => ['RP-CL-STRUCT', 'CHANGELOG.md', "## [Unreleased]\n\n## [1.0.0-rc.1] - 2026-12-29\n"],
            'CHANGELOG with the section twice' => ['RP-CL-STRUCT', 'CHANGELOG.md', "## [1.0.0-rc.1]\n\n## [1.0.0-rc.1] - 2026-12-29\n"],
            'CHANGELOG with the section below another release' => ['RP-CL-STRUCT', 'CHANGELOG.md', "## [Unreleased]\n\n## [0.9.0] - 2026-01-01\n\n## [1.0.0-rc.1]\n"],
            'CHANGELOG with the section above Unreleased' => ['RP-CL-STRUCT', 'CHANGELOG.md', "## [1.0.0-rc.1]\n\n## [Unreleased]\n"],
            'CHANGELOG with the section in an example only' => ['RP-CL-STRUCT', 'CHANGELOG.md', "## [Unreleased]\n\n````markdown\n```\n## [1.0.0-rc.1]\n````\n"],
        ];
    }

    #[DataProvider('defects')]
    public function testADefectFailsItsObligationOnly(string $obligation, string $file, string $contents): void
    {
        self::assertSame([$obligation], self::failed([$file => $contents]));
    }

    public function testASectionAfterACodeBlockIsRead(): void
    {
        self::assertSame([], self::failed(['CHANGELOG.md' => "~~~\n## [9.9.9]\n~~~\n\n## [1.0.0-rc.1]\n"]));
    }

    public function testTheContributingGuideNamesTheRequiredLines(): void
    {
        $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/CONTRIBUTING.md');

        foreach (ReleasePresentation::requiredLines(ReleaseTarget::parse(ReleaseFixture::TARGET)) as $required) {
            foreach ($required['lines'] as $line) {
                self::assertMatchesRegularExpression('/^\| `' . preg_quote($required['file'], '/') . '` \| `+' . preg_quote($line, '/') . '`+ \|$/m', $guide);
            }
        }
    }

    public function testEveryObligationOfTheStandardHasAnOwner(): void
    {
        $all = [...ReleasePresentation::MECHANICAL, ...ReleasePresentation::LEAD_REVIEW];
        $standard = ['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-CL-STRUCT', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE', 'RP-NO-FALSE-PUB', 'RP-TIME-SCOPE', 'RP-CL-SEMANTIC'];

        self::assertSame($standard, array_values(array_unique($all)));
        self::assertSame(['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'], array_values(array_intersect(ReleasePresentation::MECHANICAL, ReleasePresentation::LEAD_REVIEW)), 'These three need both.');
    }
}
