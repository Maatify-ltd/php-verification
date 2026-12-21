<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Exception\ConsumptionNotReservedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\VerificationCodeExpiredException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every duration is elapsed time (#39 F10): for one instant, the issuance bound, a flow's lifetime, a reservation
 * and the purge decide the same in UTC and in a zone whose clock changes, on the day it moves forward, the day it
 * moves back, and a control day. Each scenario runs on the library's real path and MariaDB; only the timezone of
 * the injected clock differs between the cases of one transition.
 */
final class ElapsedTimeAcrossClockChangesTest extends EngineTestCase
{
    private const int LIFETIME = 120;
    private const int RESERVATION = 30;
    private const int WINDOW = 1800;

    /**
     * The clock's timezone and the UTC instant at which that zone's clock changes (the control day has no change;
     * the UTC cases use the Cairo instants, so they are the reference for the same moments).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function clockChanges(): iterable
    {
        yield 'UTC at the Cairo forward change' => ['UTC', '2026-04-23 22:00:00'];
        yield 'Cairo forward' => ['Africa/Cairo', '2026-04-23 22:00:00'];
        yield 'UTC at the Cairo back change' => ['UTC', '2026-10-29 21:00:00'];
        yield 'Cairo back' => ['Africa/Cairo', '2026-10-29 21:00:00'];
        yield 'Cairo control day' => ['Africa/Cairo', '2026-04-22 22:00:00'];
        yield 'New York forward' => ['America/New_York', '2026-03-08 07:00:00'];
        yield 'New York back' => ['America/New_York', '2026-11-01 06:00:00'];
    }

    /**
     * Issued 600 s before an instant 15 min after the change, with one issuance per 1800 s: refused for exactly the
     * 1200 s that are left, then allowed once they have passed, whatever the zone.
     */
    #[DataProvider('clockChanges')]
    public function testTheIssuanceBoundCountsElapsedTime(string $zone, string $change): void
    {
        $this->clockAt($zone, $change, '+5 minutes');
        $first = $this->service->startFlow($this->actor(), $this->email());
        self::assertInstanceOf(StartedDTO::class, $first);
        $this->service->invalidateAllFor($this->actor(), $this->email());

        $this->clock->advance('+600 seconds');
        self::assertSame(1200, $this->rateLimitedFor(), 'The issuance 600 s ago is inside the 1800 s window.');

        $this->clock->advance('+1199 seconds');
        self::assertSame(1, $this->rateLimitedFor(), 'One second is still left.');

        $this->clock->advance('+1 seconds');
        self::assertInstanceOf(StartedDTO::class, $this->service->startFlow($this->actor(), $this->email()), 'The issuance has left the window.');
    }

    /**
     * Issued 15 s before the change with a 120 s lifetime: still live after 119 s, expired after 121 s, and the
     * stored expiry is 120 s after the stored creation.
     */
    #[DataProvider('clockChanges')]
    public function testAFlowExpiresAfterItsLifetimeOfElapsedTime(string $zone, string $change): void
    {
        $this->clockAt($zone, $change, '-15 seconds');
        $issued = $this->issued();
        self::assertSame(self::LIFETIME, $this->secondsBetween('created_at', 'expires_at', $issued->flowId->value));
        self::assertSame(self::LIFETIME, $issued->expiresAt->getTimestamp() - $this->clock->now()->getTimestamp());

        $this->clock->advance('+119 seconds');
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal()), $issued->flowId)), 'Still live: a wrong code is a wrong code.');

        $this->clock->advance('+2 seconds');
        self::assertSame(VerificationCodeExpiredException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal(), $issued->flowId)));
    }

    /**
     * Reserved 15 s before the change for 30 s: the consumer's transaction can finalize after 29 s and not after
     * 31 s, and the stored end is 30 s after the reservation.
     */
    #[DataProvider('clockChanges')]
    public function testAReservationEndsAfterItsElapsedSeconds(string $zone, string $change): void
    {
        $this->clockAt($zone, $change, '-25 seconds');
        $issued = $this->issued();
        $this->clock->advance('+10 seconds');
        $reservation = $this->service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);
        self::assertSame(self::RESERVATION, $this->secondsBetween('ended_at', 'consume_until', $issued->flowId->value, $this->clock->now()));

        $this->clock->advance('+29 seconds');
        $this->pdo->beginTransaction();
        self::assertNull($this->thrown(fn() => $this->service->finalizeConsumption($reservation)), 'Inside the reservation.');
        $this->pdo->rollBack();

        $this->clock->advance('+2 seconds');
        $this->pdo->beginTransaction();
        self::assertSame(ConsumptionNotReservedException::class, $this->thrown(fn() => $this->service->finalizeConsumption($reservation)), 'The reservation has ended.');
        $this->pdo->rollBack();
    }

    /**
     * A refused verification with no live flow and an issued-then-invalidated flow, 600 s before an instant 15 min
     * after the change: a purge with an 1800 s retention keeps the flow, the scope and its failure until the
     * retention is complete, and deletes them only after it.
     */
    #[DataProvider('clockChanges')]
    public function testThePurgeKeepsRecordsAndTheFailureBudgetUntilTheRetentionIsComplete(string $zone, string $change): void
    {
        $this->clockAt($zone, $change, '+5 minutes');
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), '000000')));
        self::assertInstanceOf(StartedDTO::class, $this->service->startFlow($this->actor(), $this->email()));
        $this->service->invalidateAllFor($this->actor(), $this->email());
        $purge = VerificationFactory::purgeFromPdo($this->pdo, new VerificationPolicyRegistry([self::policy()]), $this->clock);
        self::assertSame(self::WINDOW, $purge->minimumRetentionSeconds());

        $this->clock->advance('+600 seconds');
        $report = $purge->run(self::WINDOW);
        self::assertSame([0, 0], [$report->flowsDeleted, $report->scopesDeleted], 'Everything is 600 s old.');
        self::assertSame(1, $this->failures(), 'The failure still counts.');

        $this->clock->advance('+1200 seconds');
        $report = $purge->run(self::WINDOW);
        self::assertSame([0, 0], [$report->flowsDeleted, $report->scopesDeleted], 'Exactly the retention: not yet older than it.');
        self::assertSame(1, $this->countRows(Tables::LEDGER));

        $this->clock->advance('+1 seconds');
        $report = $purge->run(self::WINDOW);
        self::assertSame([1, 1], [$report->flowsDeleted, $report->scopesDeleted], 'Past the retention.');
        self::assertSame(0, $this->countRows(Tables::SCOPES));
    }

    private static function policy(): VerificationPolicy
    {
        return new VerificationPolicy(
            actorType: new ActorType('customer'),
            purpose: new VerificationPurpose('email_verification'),
            codeKind: CodeKindEnum::Otp,
            codeLength: 6,
            ttlSeconds: self::LIFETIME,
            maxAttempts: 3,
            verificationFailureBudget: 5,
            failureBudgetWindowSeconds: self::WINDOW,
            resendCooldownSchedule: [1],
            resendCooldownWindowSeconds: self::WINDOW,
            maxReleasesPerWindow: 0,
            issuanceLimits: [self::WINDOW => 1],
        );
    }

    /** The clock at `$change` moved by `$offset` (elapsed time), in `$zone`; the service is rebuilt on it. */
    private function clockAt(string $zone, string $change, string $offset): void
    {
        $at = (new DateTimeImmutable($change, new DateTimeZone('UTC')))->modify($offset)->format('Y-m-d H:i:s.u');
        $this->clock = MutableClock::atIn($at, $zone);
        self::assertSame($zone, $this->clock->now()->getTimezone()->getName());
        $this->service = $this->build([self::policy()], reservationSeconds: self::RESERVATION);
    }

    private function rateLimitedFor(): int
    {
        try {
            $this->service->startFlow($this->actor(), $this->email());
        } catch (VerificationRateLimitedException $exception) {
            return $exception->retryAfterSeconds;
        }

        self::fail('The issuance was allowed.');
    }

    private function failures(): int
    {
        $scope = $this->scopeRow();

        return $this->intCol($scope, 'failure_total') - $this->intCol($scope, 'failure_base');
    }

    /** Whole seconds between two stored instants of a flow; `$from` may be given instead of a column. */
    private function secondsBetween(string $fromColumn, string $toColumn, int $flowId, ?DateTimeImmutable $from = null): int
    {
        $row = $this->flowRow($flowId);
        $utc = new DateTimeZone('UTC');
        $to = new DateTimeImmutable((string) $this->strCol($row, $toColumn), $utc);
        $start = $from ?? new DateTimeImmutable((string) $this->strCol($row, $fromColumn), $utc);

        return $to->getTimestamp() - $start->getTimestamp();
    }
}
