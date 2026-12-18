<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/**
 * The Package Reference must assign each operation to the stage the approved build plan assigns it to.
 */
final class ReferenceStageAccountingTest extends TestCase
{
    public function testInvalidationAndErasureAreAssignedToTheStageThePlanNames(): void
    {
        $root = dirname(__DIR__, 3);
        $plan = (string) file_get_contents($root . '/docs/build-plan.md');
        $reference = (string) file_get_contents($root . '/VERIFICATION_PACKAGE_REFERENCE.md');

        self::assertMatchesRegularExpression('/^\| \*\*P4\*\* \|[^\n]*`invalidateAllFor` و`eraseActor`/m', $plan);

        foreach (['invalidateAllFor', 'eraseActor'] as $operation) {
            self::assertMatchesRegularExpression('/^\| `' . $operation . '\([^\n]*\| P4 \|$/m', $reference, $operation);
        }
    }

    public function testTheContractStatusDistinguishesAvailabilityProvisionalityAndTheFreeze(): void
    {
        $reference = (string) file_get_contents(dirname(__DIR__, 3) . '/VERIFICATION_PACKAGE_REFERENCE.md');

        foreach (['available and installable', 'provisional and unreleased', 'gate G1', 'PROVISIONAL_EXPOSURE'] as $term) {
            self::assertStringContainsString($term, $reference, $term);
        }

        self::assertStringNotContainsString('not exposed to any consumer', $reference);
    }
}
