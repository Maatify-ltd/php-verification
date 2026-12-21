<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Engine;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Service\Cooldown;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\DTO\LedgerEntryDTO;
use Maatify\Verification\Tests\Support\Policies;
use PHPUnit\Framework\TestCase;

/**
 * The cooldown ladder and floor (design 3.6) as pure arithmetic over ledger entries.
 */
final class CooldownTest extends TestCase
{
    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-06-01 ' . $time, new DateTimeZone('UTC'));
    }

    /**
     * @param list<array{0: string, 1?: FlowStateEnum}> $rows
     *
     * @return list<LedgerEntryDTO>
     */
    private function entries(array $rows): array
    {
        $entries = [];

        foreach ($rows as $index => $row) {
            $entries[] = new LedgerEntryDTO($index + 1, $this->at($row[0]), $row[1] ?? FlowStateEnum::Expired);
        }

        return $entries;
    }

    private function wait(?DateTimeImmutable $until, string $now): int
    {
        return Cooldown::secondsUntil($until, $this->at($now));
    }

    public function testNoEntriesMeansNoWait(): void
    {
        self::assertNull(Cooldown::startAllowedAt(Policies::email(), []));
    }

    /**
     * The documented ladder 60 / 120 / 300, the last value holding: n counted flows wait the n-th schedule value.
     */
    public function testTheLadderClimbsAndTheLastStepHolds(): void
    {
        $policy = Policies::email();

        self::assertEquals($this->at('10:01:00'), Cooldown::startAllowedAt($policy, $this->entries([['10:00:00']])));
        self::assertEquals($this->at('10:03:00'), Cooldown::startAllowedAt($policy, $this->entries([['10:00:00'], ['10:01:00']])));
        self::assertEquals(
            $this->at('10:08:00'),
            Cooldown::startAllowedAt($policy, $this->entries([['10:00:00'], ['10:01:00'], ['10:03:00']])),
        );
        self::assertEquals(
            $this->at('10:13:00'),
            Cooldown::startAllowedAt($policy, $this->entries([['10:00:00'], ['10:01:00'], ['10:03:00'], ['10:08:00']])),
            'From the fourth flow on, the wait stays at the last step.',
        );
    }

    public function testASingleValueScheduleIsAFixedCooldown(): void
    {
        $policy = Policies::email(schedule: [90]);

        self::assertEquals($this->at('10:01:30'), Cooldown::startAllowedAt($policy, $this->entries([['10:00:00']])));
        self::assertEquals($this->at('10:04:30'), Cooldown::startAllowedAt($policy, $this->entries([['10:00:00'], ['10:03:00']])));
    }

    public function testAReleasedFlowIsNotAStepButStillHoldsTheFloor(): void
    {
        $policy = Policies::email(maxReleases: 1);
        $entries = $this->entries([['10:00:00'], ['10:01:00', FlowStateEnum::Released]]);

        // One counted step (the first flow) => 60 s from it would be 10:01:00, but the floor of the released
        // flow (60 s from 10:01:00) holds later.
        self::assertEquals($this->at('10:02:00'), Cooldown::startAllowedAt($policy, $entries));
    }

    public function testTheFloorHoldsEvenWhenEveryFlowIsReleased(): void
    {
        $policy = Policies::email(maxReleases: 3);
        $entries = $this->entries([
            ['10:00:00', FlowStateEnum::Released],
            ['10:01:00', FlowStateEnum::Released],
            ['10:02:00', FlowStateEnum::Released],
        ]);

        self::assertEquals($this->at('10:03:00'), Cooldown::startAllowedAt($policy, $entries), 'Floor = first schedule value after the last entry.');
    }

    public function testReleasesBeyondTheAllowanceCountAsSteps(): void
    {
        $policy = Policies::email(maxReleases: 1);
        $entries = $this->entries([
            ['10:00:00', FlowStateEnum::Released],
            ['10:01:00', FlowStateEnum::Released],
            ['10:02:00', FlowStateEnum::Released],
        ]);

        // The oldest release is free; the other two count: two steps => 120 s after the last counted one.
        self::assertEquals($this->at('10:04:00'), Cooldown::startAllowedAt($policy, $entries));
    }

    public function testZeroReleaseAllowanceCountsEveryRelease(): void
    {
        $policy = Policies::email(maxReleases: 0);

        self::assertEquals(
            $this->at('10:03:00'),
            Cooldown::startAllowedAt($policy, $this->entries([['10:00:00', FlowStateEnum::Released], ['10:01:00', FlowStateEnum::Released]])),
        );
    }

    public function testSecondsAreRoundedUpAndNeverNegative(): void
    {
        $until = $this->at('10:00:00.400000');

        self::assertSame(1, $this->wait($until, '09:59:59.900000'), 'Half a second rounds up to a full second.');
        self::assertSame(1, $this->wait($until, '09:59:59.401000'));
        self::assertSame(2, $this->wait($until, '09:59:58.900000'));
        self::assertSame(0, $this->wait($until, '10:00:00.400000'), 'At the instant itself nothing is left.');
        self::assertSame(0, $this->wait($until, '11:00:00'));
        self::assertSame(0, Cooldown::secondsUntil(null, $this->at('10:00:00')));
    }

    /**
     * F11: the remainder is counted in whole microseconds, so 1,000,001 microseconds is two seconds at any date of
     * the storable range, including before 1970 and in the last year, where a float of the timestamp loses it.
     */
    public function testAOneMicrosecondRemainderRoundsUpAtEveryDate(): void
    {
        $utc = new DateTimeZone('UTC');

        foreach (['1000-01-01 00:00:00.100000', '1969-12-31 23:59:58.100000', '1969-12-31 23:59:59.500000', '2026-06-01 10:00:00.100000', '9999-12-31 12:00:00.100000', '9999-12-31 23:59:57.999998'] as $start) {
            $now = new DateTimeImmutable($start, $utc);

            self::assertSame(2, Cooldown::secondsUntil($now->modify('+1000001 microseconds'), $now), $start . ': one second and one microsecond.');
            self::assertSame(1, Cooldown::secondsUntil($now->modify('+1000000 microseconds'), $now), $start . ': exactly one second.');
            self::assertSame(1, Cooldown::secondsUntil($now->modify('+1 microseconds'), $now), $start . ': one microsecond still waits.');
            self::assertSame(1, Cooldown::secondsUntil($now->modify('+999999 microseconds'), $now), $start);
            self::assertSame(0, Cooldown::secondsUntil($now, $now), $start . ': the instant itself has nothing left.');
            self::assertSame(0, Cooldown::secondsUntil($now->modify('-1 microseconds'), $now), $start . ': the past has nothing left.');
        }
    }

    public function testTheWholeStorableRangeIsCountedExactly(): void
    {
        $utc = new DateTimeZone('UTC');
        $earliest = new DateTimeImmutable('1000-01-01 00:00:00.000000', $utc);
        $latest = new DateTimeImmutable('9999-12-31 23:59:59.999999', $utc);

        self::assertSame(253402300799 + 30610224000 + 1, Cooldown::secondsUntil($latest, $earliest), 'Seconds of the range plus the last microsecond, rounded up.');
        self::assertSame(0, Cooldown::secondsUntil($earliest, $latest));
    }

    public function testTheWaitDoesNotDependOnTheTimezonesOfItsInstants(): void
    {
        $now = new DateTimeImmutable('2026-10-29 20:59:45.250000', new DateTimeZone('UTC'));
        $until = $now->modify('+1000001 microseconds');

        foreach (['Africa/Cairo', 'America/New_York', 'Asia/Riyadh'] as $zone) {
            $local = new DateTimeZone($zone);
            self::assertSame(2, Cooldown::secondsUntil($until->setTimezone($local), $now), $zone);
            self::assertSame(2, Cooldown::secondsUntil($until, $now->setTimezone($local)), $zone);
        }
    }
}
