<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Release;

use InvalidArgumentException;
use Maatify\Verification\Tooling\Release\ReleaseTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/release/bootstrap.php';

/** The release tools work on one exact version and name its lifecycle; anything looser is refused. */
final class ReleaseTargetTest extends TestCase
{
    public function testAStableVersionAndAReleaseCandidateAreTargets(): void
    {
        self::assertSame('Stable', ReleaseTarget::parse('1.0.0')->lifecycle());
        self::assertSame('Release Candidate', ReleaseTarget::parse('1.0.0-rc.1')->lifecycle());
        self::assertSame('v1.10.0-rc.12', ReleaseTarget::parse('1.10.0-rc.12')->tag());
    }

    /** @return list<array{string}> */
    public static function otherTexts(): array
    {
        return [[''], ['v1.0.0'], ['1.0'], ['^1.0.0'], ['1.0.0-rc'], ['1.0.0-rc.0'], ['1.0.0-RC1'], ['1.0.0-beta.1'], ['01.0.0'], ['1.0.0+build'], ["1.0.0\n"], ['dev-main']];
    }

    #[DataProvider('otherTexts')]
    public function testAnythingElseIsRefused(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReleaseTarget::parse($text);
    }

    public function testAReportedVersionMatchesWithOrWithoutTheTagPrefixOnly(): void
    {
        $target = ReleaseTarget::parse('1.0.0-rc.1');

        self::assertTrue($target->isVersion('1.0.0-rc.1'));
        self::assertTrue($target->isVersion('v1.0.0-rc.1'));

        foreach (['1.0.0', '1.0.0-rc.10', 'vv1.0.0-rc.1', null] as $other) {
            self::assertFalse($target->isVersion($other));
        }
    }
}
