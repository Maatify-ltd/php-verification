<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/**
 * D11 has one authority: the default actor type is resolved by `ActorKeyFactory` before the service call, in the
 * design and in the Package Reference alike.
 */
final class DefaultActorTypeAuthorityTest extends TestCase
{
    public function testTheDesignHasASingleDefaultActorTypeBulletThatNamesTheFactory(): void
    {
        $design = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/design.md');

        self::assertSame(1, substr_count($design, '- **النوع الافتراضي:**'));
        self::assertStringNotContainsString('تُحلّه `VerificationService` عند الاستدعاء', $design);
        self::assertStringNotContainsString('نقطة الدخول (قرار P1)', $design);
        self::assertMatchesRegularExpression('/- \*\*النوع الافتراضي:\*\*[^\n]*ActorKeyFactory[^\n]*قبل[^\n]*ActorTypeRequiredException/u', $design);
    }

    public function testTheReferenceAgreesAndTheServiceSignatureStaysExplicit(): void
    {
        $root = dirname(__DIR__, 3);
        $reference = (string) file_get_contents($root . '/VERIFICATION_PACKAGE_REFERENCE.md');

        self::assertStringContainsString('ActorKeyFactory::make', $reference);
        self::assertStringContainsString('ActorTypeRequiredException', $reference);
        self::assertStringNotContainsString('?ActorType', (string) file_get_contents($root . '/src/Service/VerificationServiceInterface.php'));
    }
}
