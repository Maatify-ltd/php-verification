<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/**
 * The current-state documents describe what exists, not the build stages it was made in, and the Package Reference
 * lists every operation of the service contract.
 */
final class ReferenceStageAccountingTest extends TestCase
{
    private const array CURRENT_DOCS = ['README.md', 'VERIFICATION_PACKAGE_REFERENCE.md', 'docs/guides/USAGE_GUIDE.md', 'schema/README.md', 'CONTRIBUTING.md', 'llms.txt'];

    public function testTheCurrentDocumentsCarryNoBuildStageLanguage(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (self::CURRENT_DOCS as $doc) {
            $content = (string) file_get_contents($root . '/' . $doc);
            self::assertDoesNotMatchRegularExpression('/\bP[0-7]C?\b/', $content, $doc . ' names a build phase.');
            self::assertDoesNotMatchRegularExpression('/\b(in this stage|later stages?|this stage|foundation \(P0\)|Filled by|Implemented by)\b/i', $content, $doc . ' carries stage language.');
        }
    }

    public function testEveryOperationOfTheServiceContractIsInTheReferenceTable(): void
    {
        $reference = (string) file_get_contents(dirname(__DIR__, 3) . '/VERIFICATION_PACKAGE_REFERENCE.md');
        $methods = array_map(
            static fn(\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(\Maatify\Verification\Service\VerificationServiceInterface::class))->getMethods(),
        );

        self::assertCount(12, $methods);

        foreach ($methods as $method) {
            self::assertMatchesRegularExpression('/^\| `' . $method . '\(/m', $reference, $method);
        }
    }

    public function testTheContractStatusDistinguishesAvailabilityTheReleaseCandidateAndTheSignaturePin(): void
    {
        $reference = (string) file_get_contents(dirname(__DIR__, 3) . '/VERIFICATION_PACKAGE_REFERENCE.md');

        foreach (['available and installable', 'that of a **release candidate**', 'does not establish a supported Stable release line', 'Public Contract Evolution Standard', 'applies to it', 'first versioned baseline', 'not a release or a compatibility commitment'] as $term) {
            self::assertStringContainsString($term, $reference, $term);
        }

        self::assertStringNotContainsString('not exposed to any consumer', $reference);
        self::assertStringNotContainsString('PROVISIONAL_EXPOSURE', $reference, 'That state is reserved for an Independent Base.');
    }
}
