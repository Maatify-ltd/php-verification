<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use DateTimeImmutable;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\DTO\LedgerEntryDTO;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Repository\Pdo\Timestamp;

/**
 * The resend cooldown: the escalating ladder plus the floor (design 3.6), computed from the ledger alone.
 *
 * The ledger entries of the scope created inside the policy's cooldown window, oldest first, are the input.
 *
 * The ladder: every entry is one step, except that the oldest `maxReleasesPerWindow` entries in state `released`
 * are not counted (a released issuance was never delivered). With `n` counted steps the next flow may start
 * `schedule[min(n, count) - 1]` seconds after the most recent counted step; the last schedule value then holds.
 * No counted step means no ladder wait.
 *
 * The floor: whatever the releases, two flows of one scope are never closer than the first schedule value, so a
 * caller that releases after every failure and uses no throttle still cannot issue without limit.
 *
 * The wait ends at the later of the two instants.
 *
 * @internal
 */
final class Cooldown
{
    private function __construct() {}

    /**
     * The earliest instant a new flow may start: `null` when there are no entries, otherwise an instant that may
     * already have passed (compare it with the current time).
     *
     * @param list<LedgerEntryDTO> $entries Entries created inside the cooldown window, oldest first.
     */
    public static function startAllowedAt(VerificationPolicy $policy, array $entries): ?DateTimeImmutable
    {
        if ($entries === []) {
            return null;
        }

        $last = $entries[array_key_last($entries)];
        $until = Timestamp::shifted($last->createdAt, $policy->cooldownFloorSeconds());

        $skippable = $policy->maxReleasesPerWindow;
        $counted = [];

        foreach ($entries as $entry) {
            if ($entry->state === FlowStateEnum::Released && $skippable > 0) {
                --$skippable;

                continue;
            }

            $counted[] = $entry;
        }

        if ($counted !== []) {
            $schedule = $policy->resendCooldownSchedule;
            $wait = $schedule[min(count($counted), count($schedule)) - 1];
            $ladderUntil = Timestamp::shifted($counted[array_key_last($counted)]->createdAt, $wait);

            if ($ladderUntil > $until) {
                $until = $ladderUntil;
            }
        }

        return $until;
    }

    /**
     * Whole seconds from `$now` until `$until`, rounded up; `0` when it has passed or there is nothing to wait for.
     *
     * Counted in integer microseconds, so a remainder of a single microsecond still rounds up at any date of the
     * storable range (a float of the timestamp has too few digits for that), whatever the two timezones.
     */
    public static function secondsUntil(?DateTimeImmutable $until, DateTimeImmutable $now): int
    {
        if ($until === null || $until <= $now) {
            return 0;
        }

        $microseconds = ($until->getTimestamp() - $now->getTimestamp()) * 1_000_000 + ((int) $until->format('u') - (int) $now->format('u'));

        return intdiv($microseconds + 999_999, 1_000_000);
    }
}
