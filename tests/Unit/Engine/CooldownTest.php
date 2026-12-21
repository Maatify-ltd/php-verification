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
}
