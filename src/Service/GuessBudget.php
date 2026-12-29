<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use DateTimeImmutable;
use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Repository\Pdo\Timestamp;

/**
 * The scope's shared guess budget, as pure arithmetic over the scope row.
 *
 * Two monotonic counters live on the row: `failure_total` never decreases and `failure_base` only rises; the effective
 * count is their difference. The fixed window starts when a charge is recorded while the count is zero or the previous
 * window has ended; a refusal because of the budget never starts one. A charge is a failed attempt and, under an
 * eligibility-neutral policy, also the attempt that an immediate consumption proved, where the columns count attempts
 * and nothing resets them early. In every other case a success ends the sequence: the engine then sets the base to the
 * total and clears the window. Once a window has ended the count is treated as zero even though the stored values
 * still differ, and the next charge rebases them.
 *
 * @internal
 */
final class GuessBudget
{
    private function __construct() {}

    /**
     * The scope as it reads once the pending budget reset is applied at `$now`, without writing it. A successful
     * reserved consumption leaves that reset for the next write under the scope lock: `$consumedMark` is the highest
     * budget mark of the scope's consumed flows. The service and the management reads take the rule from here; the
     * management filters and sort repeat it in SQL (`ManagementQueryRepository::countedAttempts`), so a change to
     * one is a change to both.
     */
    public static function withPendingReset(ScopeRowDTO $scope, ?int $consumedMark, DateTimeImmutable $now): ScopeRowDTO
    {
        if ($consumedMark === null || $consumedMark <= $scope->failureBase) {
            return $scope;
        }

        $base = min($consumedMark, $scope->failureTotal);

        return new ScopeRowDTO(
            $scope->id,
            $scope->actorType,
            $scope->actorId,
            $scope->purpose,
            $scope->latestFlowId,
            $scope->failureTotal,
            $base,
            $scope->failureTotal > $base ? $now : null,
            $scope->createdAt,
        );
    }

    /**
     * The instant the current window ends, or `null` when no window was ever started (or a success cleared it).
     */
    public static function windowEnd(ScopeRowDTO $scope, VerificationPolicy $policy): ?DateTimeImmutable
    {
        return $scope->failureWindowStartedAt === null ? null : Timestamp::shifted($scope->failureWindowStartedAt, $policy->failureBudgetWindowSeconds);
    }

    /** The charges counted in the current window; zero once the window has ended. */
    public static function count(ScopeRowDTO $scope, VerificationPolicy $policy, DateTimeImmutable $now): int
    {
        $end = self::windowEnd($scope, $policy);

        if ($end === null || $end <= $now) {
            return 0;
        }

        return max(0, $scope->failureTotal - $scope->failureBase);
    }

    /** Whether the charges of the current window have used up the budget; never once the window has ended. */
    public static function isExhausted(ScopeRowDTO $scope, VerificationPolicy $policy, DateTimeImmutable $now): bool
    {
        return self::count($scope, $policy, $now) >= $policy->verificationFailureBudget;
    }

    /** Seconds until the window ends, rounded up; at least 1 while it is running. */
    public static function retryAfterSeconds(ScopeRowDTO $scope, VerificationPolicy $policy, DateTimeImmutable $now): int
    {
        return Cooldown::secondsUntil(self::windowEnd($scope, $policy), $now);
    }

    /**
     * The counters after one more charge.
     *
     * @return array{total: int, base: int, startedAt: DateTimeImmutable}
     */
    public static function afterCharge(ScopeRowDTO $scope, VerificationPolicy $policy, DateTimeImmutable $now): array
    {
        if (self::count($scope, $policy, $now) === 0) {
            return ['total' => $scope->failureTotal + 1, 'base' => $scope->failureTotal, 'startedAt' => $now];
        }

        return [
            'total' => $scope->failureTotal + 1,
            'base' => $scope->failureBase,
            'startedAt' => $scope->failureWindowStartedAt ?? $now,
        ];
    }
}
