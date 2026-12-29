<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Service\PurgeExpiredCodes;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * The policy contract has no ceiling for the cooldown window or an issuance window (design 3.7), so a very large value
 * is the consumer's choice. What the library owes is that such a value is represented and computed correctly: a window longer than
 * the date range the arithmetic and the `DATETIME(6)` columns can represent means "everything that was ever
 * recorded is inside it", never a date that wrapped into the future and made the protection vanish.
 */
final class ExtremePolicyValuesTest extends EngineTestCase
{
    private const int HUGE = PHP_INT_MAX;

    /** A policy whose resend cooldown counts over `$window` seconds. */
    private function windowedPolicy(int $window): VerificationPolicy
    {
        return new VerificationPolicy(
            actorType: new ActorType('customer'),
            purpose: new VerificationPurpose('email_verification'),
            codeKind: \Maatify\Verification\Enum\CodeKindEnum::Otp,
            codeLength: 6,
            ttlSeconds: 600,
            maxAttempts: 3,
            verificationFailureBudget: 5,
            failureBudgetWindowSeconds: 3600,
            resendCooldownSchedule: [60, 120, 300],
            resendCooldownWindowSeconds: $window,
            maxReleasesPerWindow: 1,
        );
    }

    public function testAnIssuanceWindowLongerThanTheDateRangeStillCountsEveryRecordedIssuance(): void
    {
        $service = $this->build([Policies::email(limits: [self::HUGE => 1])]);
        self::assertInstanceOf(IssuedDTO::class, $service->issue($this->actor(), $this->email()));
        $this->clock->advance('+301 seconds');

        $thrown = $this->thrown(fn() => $service->issue($this->actor(), $this->email()));

        self::assertSame(VerificationRateLimitedException::class, $thrown, 'The single allowance of the huge window is spent.');
    }

    public function testAnIssuanceRefusalOfAHugeWindowReportsAWaitThatDoesNotWrapToZero(): void
    {
        $service = $this->build([Policies::email(limits: [self::HUGE => 1])]);
        self::assertInstanceOf(IssuedDTO::class, $service->issue($this->actor(), $this->email()));
        $this->clock->advance('+301 seconds');

        try {
            $service->issue($this->actor(), $this->email());
            self::fail('The second issuance must be refused.');
        } catch (VerificationRateLimitedException $refusal) {
            self::assertGreaterThan(86400 * 365, $refusal->retryAfterSeconds, 'The refusal waits for a window that is effectively unbounded.');
        }
    }

    public function testACooldownWindowLongerThanTheDateRangeStillCountsEveryRecordedFlow(): void
    {
        $service = $this->build([$this->windowedPolicy(self::HUGE)]);
        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive));

        $second = $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive);

        self::assertInstanceOf(CooldownActiveDTO::class, $second, 'The first flow is inside the window, so the resend cooldown applies.');
    }

    public function testAPurgeWithAHugeRetentionDeletesNothingThatEndedRecently(): void
    {
        $policy = $this->windowedPolicy(self::HUGE);
        $service = $this->build([$policy]);
        $started = $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive);
        self::assertInstanceOf(StartedDTO::class, $started);
        $service->invalidateAllFor($this->actor());
        $before = $this->countRows(Tables::LEDGER);
        self::assertSame(1, $before);

        $purge = VerificationFactory::purgeFromPdo($this->pdo, new VerificationPolicyRegistry([$policy]), $this->clock);
        $report = $purge->run(self::HUGE);

        self::assertSame(0, $report->flowsDeleted, 'A retention longer than the date range keeps everything.');
        self::assertSame($before, $this->countRows(Tables::LEDGER));
    }

    /** A record at the earliest storable instant is inside a window that covers all of history (strict comparison). */
    public function testARecordAtTheEarliestStorableInstantIsInsideAWindowCoveringAllHistory(): void
    {
        $service = $this->build([Policies::email(limits: [self::HUGE => 1])]);
        self::assertInstanceOf(IssuedDTO::class, $service->issue($this->actor(), $this->email()));
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `created_at` = '1000-01-01 00:00:00.000000'");
        $this->clock->advance('+301 seconds');

        $thrown = $this->thrown(fn() => $service->issue($this->actor(), $this->email()));

        self::assertSame(VerificationRateLimitedException::class, $thrown, 'The oldest storable record still counts.');
    }
}
