<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\UnsupportedPolicyException;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A policy that would cancel a protection must not be constructible (design 3.4, 3.6, 3.7, R11).
 */
final class PolicyTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private static function policy(array $overrides = []): VerificationPolicy
    {
        $arguments = array_merge([
            'actorType' => new ActorType('customer'),
            'purpose' => new VerificationPurpose('email_verification'),
            'codeKind' => CodeKindEnum::Otp,
            'codeLength' => 6,
            'ttlSeconds' => 600,
            'maxAttempts' => 5,
            'verificationFailureBudget' => 10,
            'failureBudgetWindowSeconds' => 3600,
            'resendCooldownSchedule' => [60, 120, 300],
            'resendCooldownWindowSeconds' => 3600,
        ], $overrides);

        return (new \ReflectionClass(VerificationPolicy::class))->newInstanceArgs($arguments);
    }

    /**
     * @param array<string, mixed> $overrides
     * @param class-string<\Throwable> $exception
     */
    private function assertRefused(array $overrides, string $exception = InvalidPolicyException::class): void
    {
        try {
            self::policy($overrides);
            self::fail('A policy that weakens a protection was accepted: ' . json_encode(array_map(
                static fn(mixed $value): mixed => is_object($value) ? $value::class : $value,
                $overrides,
            )));
        } catch (\Throwable $thrown) {
            self::assertInstanceOf($exception, $thrown);
        }
    }

    public function testAValidPolicyKeepsItsValuesAndDerivesTheLadderEnds(): void
    {
        $policy = self::policy();

        self::assertSame([60, 120, 300], $policy->resendCooldownSchedule);
        self::assertSame(60, $policy->cooldownFloorSeconds());
        self::assertSame(300, $policy->longestCooldownSeconds());
        self::assertSame(1, $policy->maxLiveFlows);
        self::assertSame(VerificationPolicy::DEFAULT_ISSUANCE_LIMITS, $policy->issuanceLimits);
        self::assertFalse($policy->eligibilityNeutral);
        self::assertSame(0, $policy->maxReleasesPerWindow);
    }

    public function testASingleCooldownValueIsTheFixedCooldown(): void
    {
        $policy = self::policy(['resendCooldownSchedule' => [60], 'resendCooldownWindowSeconds' => 60]);

        self::assertSame(60, $policy->cooldownFloorSeconds());
        self::assertSame(60, $policy->longestCooldownSeconds());
    }

    public function testBoundariesAreAccepted(): void
    {
        self::assertSame(900, self::policy([
            'resendCooldownSchedule' => [900],
            'resendCooldownWindowSeconds' => 900,
        ])->longestCooldownSeconds());
        self::assertSame(86400, self::policy(['ttlSeconds' => 86400])->ttlSeconds);
        self::assertSame(86400, self::policy(['failureBudgetWindowSeconds' => 86400])->failureBudgetWindowSeconds);
        self::assertSame(5, self::policy(['verificationFailureBudget' => 5])->verificationFailureBudget);
        self::assertSame([60, 60, 60], self::policy(['resendCooldownSchedule' => [60, 60, 60]])->resendCooldownSchedule);
        self::assertSame(
            16,
            self::policy(['codeKind' => CodeKindEnum::Token, 'codeLength' => 16])->codeLength,
        );
    }

    public function testCooldownLadderRules(): void
    {
        $this->assertRefused(['resendCooldownSchedule' => []]);
        $this->assertRefused(['resendCooldownSchedule' => [0]]);
        $this->assertRefused(['resendCooldownSchedule' => [-5, 60]]);
        $this->assertRefused(['resendCooldownSchedule' => [120, 60]]);
        $this->assertRefused(['resendCooldownSchedule' => [60, 901], 'resendCooldownWindowSeconds' => 3600]);
        $this->assertRefused(['resendCooldownSchedule' => ['60']]);
        $this->assertRefused(['resendCooldownSchedule' => [60.0]]);
        $this->assertRefused(['resendCooldownSchedule' => ['a' => 60]]);
        $this->assertRefused(['resendCooldownSchedule' => [60, 120, 300], 'resendCooldownWindowSeconds' => 30]);
        $this->assertRefused(['resendCooldownSchedule' => [60, 120, 300], 'resendCooldownWindowSeconds' => 299]);
    }

    public function testBudgetAndAttemptRules(): void
    {
        $this->assertRefused(['maxAttempts' => 0]);
        $this->assertRefused(['maxAttempts' => 65536, 'verificationFailureBudget' => 65536]);
        self::assertSame(65535, self::policy(['maxAttempts' => 65535, 'verificationFailureBudget' => 65535])->maxAttempts, 'The largest stored attempt limit.');
        $this->assertRefused(['maxAttempts' => 5, 'verificationFailureBudget' => 4]);
        $this->assertRefused(['failureBudgetWindowSeconds' => 0]);
        $this->assertRefused(['failureBudgetWindowSeconds' => 86401]);
        $this->assertRefused(['ttlSeconds' => 0]);
        $this->assertRefused(['ttlSeconds' => 86401]);
    }

    public function testCodeLengthBoundsPerKind(): void
    {
        $this->assertRefused(['codeLength' => 3]);
        $this->assertRefused(['codeLength' => 11]);
        $this->assertRefused(['codeKind' => CodeKindEnum::Token, 'codeLength' => 15]);
        $this->assertRefused(['codeKind' => CodeKindEnum::Token, 'codeLength' => 65]);
        self::assertSame(4, self::policy(['codeLength' => 4])->codeLength);
        self::assertSame(10, self::policy(['codeLength' => 10])->codeLength);
    }

    public function testReleaseRules(): void
    {
        $this->assertRefused(['maxReleasesPerWindow' => -1]);
        $this->assertRefused(['eligibilityNeutral' => true, 'maxReleasesPerWindow' => 1]);
        self::assertTrue(self::policy(['eligibilityNeutral' => true, 'maxReleasesPerWindow' => 0])->eligibilityNeutral);
        self::assertSame(3, self::policy(['maxReleasesPerWindow' => 3])->maxReleasesPerWindow);
    }

    public function testOnlyOneLiveFlowIsSupported(): void
    {
        $this->assertRefused(['maxLiveFlows' => 2], UnsupportedPolicyException::class);
        $this->assertRefused(['maxLiveFlows' => 0], UnsupportedPolicyException::class);
    }

    public function testIssuanceLimitRules(): void
    {
        $this->assertRefused(['issuanceLimits' => []]);
        $this->assertRefused(['issuanceLimits' => [0 => 3]]);
        $this->assertRefused(['issuanceLimits' => [300 => 0]]);
        $this->assertRefused(['issuanceLimits' => [300 => '3']]);
        $this->assertRefused(['issuanceLimits' => ['five' => 3]]);
    }

    public function testRegistryResolvesByTypeAndPurposeTogether(): void
    {
        $customer = self::policy();
        $operator = self::policy(['actorType' => new ActorType('operator'), 'maxAttempts' => 3]);
        $registry = new VerificationPolicyRegistry([$customer, $operator]);
        $purpose = new VerificationPurpose('email_verification');

        self::assertSame($customer, $registry->get(new ActorType('customer'), $purpose));
        self::assertSame($operator, $registry->get(new ActorType('operator'), $purpose));
        self::assertTrue($registry->has(new ActorType('operator'), $purpose));
        self::assertSame([$customer, $operator], $registry->all());
    }

    public function testRegistryFailsClosedForAnUnregisteredPair(): void
    {
        $registry = new VerificationPolicyRegistry([self::policy()]);

        self::assertFalse($registry->has(new ActorType('operator'), new VerificationPurpose('email_verification')));
        self::assertFalse($registry->has(new ActorType('customer'), new VerificationPurpose('password_reset')));

        $this->expectException(PolicyNotRegisteredException::class);
        $registry->get(new ActorType('customer'), new VerificationPurpose('password_reset'));
    }

    public function testRegistryRefusesADuplicatePair(): void
    {
        $this->expectException(InvalidPolicyException::class);
        new VerificationPolicyRegistry([self::policy(), self::policy(['maxAttempts' => 4])]);
    }

    /** @return array<string, array{array<mixed>}> */
    public static function listsWithSomethingElse(): array
    {
        return [
            'a string' => [['customer']],
            'null' => [[null]],
            'an object of another class' => [[new ActorType('customer')]],
            'after a valid policy' => [[self::policy(), 1]],
        ];
    }

    /** @param array<mixed> $policies */
    #[DataProvider('listsWithSomethingElse')]
    public function testRegistryRefusesAnythingThatIsNotAPolicy(array $policies): void
    {
        $this->expectException(InvalidPolicyException::class);
        $this->expectExceptionMessage('Every registered policy must be a VerificationPolicy.');

        // Through reflection: the documented parameter type already refuses these lists in static analysis.
        (new \ReflectionClass(VerificationPolicyRegistry::class))->newInstance($policies);
    }

    public function testRegistryDoesNotConfusePairsWhoseTextsConcatenateAlike(): void
    {
        $first = self::policy(['actorType' => new ActorType('ab'), 'purpose' => new VerificationPurpose('c_d')]);
        $second = self::policy(['actorType' => new ActorType('ab_c'), 'purpose' => new VerificationPurpose('d')]);
        $registry = new VerificationPolicyRegistry([$first, $second]);

        self::assertSame($first, $registry->get(new ActorType('ab'), new VerificationPurpose('c_d')));
        self::assertSame($second, $registry->get(new ActorType('ab_c'), new VerificationPurpose('d')));
    }
}
