<?php

declare(strict_types=1);

namespace Maatify\Verification\Config;

use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Exception\UnsupportedPolicyException;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * The rules of one `(actor type, purpose)` pair. Immutable and validated on construction.
 *
 * The constructor refuses every combination that would cancel or break a protection structurally: a cooldown ladder
 * that is empty, falling, above the hard cap or longer than its counting window; a guess budget smaller than one
 * flow's attempts; a release allowance on an eligibility-neutral policy; an empty or non-positive issuance limit; or a
 * live-flow limit other than one. Time values are seconds. It also refuses a value the schema cannot store:
 * `maxAttempts` is kept per flow in a 16-bit column, so it is 1 to 65535.
 *
 * How strong a policy is remains the consumer's choice: there is deliberately no ceiling on the guess budget, on the
 * release allowance or on an issuance limit, and none on the cooldown window or an issuance window, so a consumer may
 * pick values that make a protection practically inert. Only the flow lifetime and the guess-budget window have one, of
 * 24 hours each. The library's part is to enforce whatever valid policy it is given correctly, including a window
 * longer than the date range its arithmetic and storage can represent, which counts every recorded entry instead of
 * wrapping into the future.
 */
final readonly class VerificationPolicy
{
    /** Longest flow lifetime: it bounds how long a superseded fingerprint key must stay available. */
    public const MAX_TTL_SECONDS = 86400;

    /** Largest value of the flow's stored attempt columns (`SMALLINT UNSIGNED`): a storage bound, not a policy one. */
    private const STORED_ATTEMPTS_MAX = 65535;

    /** Hard ceiling of any cooldown step, limiting how long one actor can be made to wait. */
    public const MAX_COOLDOWN_SECONDS = 900;

    /** Longest guess-budget window. */
    public const MAX_FAILURE_WINDOW_SECONDS = 86400;

    /** Shortest OTP, in digits. */
    public const MIN_OTP_LENGTH = 4;

    /** Longest OTP, in digits. */
    public const MAX_OTP_LENGTH = 10;

    /** Shortest token, in random bytes (before encoding). */
    public const MIN_TOKEN_BYTES = 16;

    /** Longest token, in random bytes (before encoding). */
    public const MAX_TOKEN_BYTES = 64;

    /** Default issuance windows of the built-in throttle: window seconds => allowed issuances. */
    public const DEFAULT_ISSUANCE_LIMITS = [300 => 3, 3600 => 10, 86400 => 20];

    /** @var non-empty-list<int> Validated ladder of waits, non-empty, non-decreasing and positive. */
    public array $resendCooldownSchedule;

    /** @var array<int, int> Validated built-in throttle windows, window seconds => allowed issuances. */
    public array $issuanceLimits;

    /**
     * Builds the policy and validates it as a whole, so an invalid one never exists.
     *
     * @param ActorType $actorType The actor type the policy applies to.
     * @param VerificationPurpose $purpose The purpose the policy applies to.
     * @param CodeKindEnum $codeKind The kind of secret issued.
     * @param int $codeLength Digits for an OTP (4 to 10) or random bytes for a token (16 to 64).
     * @param int $ttlSeconds Flow lifetime, 1 to {@see self::MAX_TTL_SECONDS}; measured from the flow start.
     * @param int $maxAttempts Attempts allowed on one flow, 1 to 65535 (the range of the flow's stored attempt
     *     columns).
     * @param int $verificationFailureBudget Failures allowed per scope across flows in one window; at least
     *     `$maxAttempts`. On an eligibility-neutral policy it is a budget of attempts: an immediate consumption also
     *     takes one unit and resets nothing.
     * @param int $failureBudgetWindowSeconds Fixed budget window, 1 to {@see self::MAX_FAILURE_WINDOW_SECONDS}.
     * @param array<mixed> $resendCooldownSchedule Non-empty list of non-decreasing positive waits before the next
     *     flow, one per ladder step; the last value repeats and is at most {@see self::MAX_COOLDOWN_SECONDS}. A single
     *     value is the fixed cooldown.
     * @param int $resendCooldownWindowSeconds Window the ladder is counted over; at least the last step.
     * @param int $maxReleasesPerWindow Releases that may be excluded from the ladder per window; 0 or more.
     * @param bool $eligibilityNeutral Whether the purpose must not reveal whether an account exists; it forbids
     *     releases and requires `$maxReleasesPerWindow` to be 0, and an immediate consumption uses up the code but
     *     leaves the flow and the budget counting.
     * @param int $maxLiveFlows Live flows allowed per scope. Only 1 is supported in this contract version.
     * @param array<mixed> $issuanceLimits Windows of the built-in throttle, window seconds => allowed issuances, all
     *     positive and non-empty. To disable the built-in throttle a consumer supplies a replacement throttle instead.
     *
     * @throws InvalidPolicyException When a value is outside the range given above, or breaks a protection
     *     structurally (see the class description).
     * @throws UnsupportedPolicyException When `$maxLiveFlows` is not 1.
     */
    public function __construct(
        public ActorType $actorType,
        public VerificationPurpose $purpose,
        public CodeKindEnum $codeKind,
        public int $codeLength,
        public int $ttlSeconds,
        public int $maxAttempts,
        public int $verificationFailureBudget,
        public int $failureBudgetWindowSeconds,
        array $resendCooldownSchedule,
        public int $resendCooldownWindowSeconds,
        public int $maxReleasesPerWindow = 0,
        public bool $eligibilityNeutral = false,
        public int $maxLiveFlows = 1,
        array $issuanceLimits = self::DEFAULT_ISSUANCE_LIMITS,
    ) {
        if ($maxLiveFlows !== 1) {
            throw new UnsupportedPolicyException('Only maxLiveFlows = 1 is supported.');
        }

        $this->assertCode();
        $this->assertLifetime();
        $this->resendCooldownSchedule = $this->validatedCooldown($resendCooldownSchedule);
        $this->assertReleases();
        $this->issuanceLimits = $this->validatedIssuanceLimits($issuanceLimits);
    }

    /**
     * The longest wait of the ladder, which is its last step.
     */
    public function longestCooldownSeconds(): int
    {
        return max($this->resendCooldownSchedule);
    }

    /**
     * The minimum gap between two consecutive flows of one scope (one actor and purpose), which is the first step. It
     * holds even when a flow was released.
     */
    public function cooldownFloorSeconds(): int
    {
        return min($this->resendCooldownSchedule);
    }

    private function assertCode(): void
    {
        [$min, $max] = $this->codeKind === CodeKindEnum::Otp
            ? [self::MIN_OTP_LENGTH, self::MAX_OTP_LENGTH]
            : [self::MIN_TOKEN_BYTES, self::MAX_TOKEN_BYTES];

        if ($this->codeLength < $min || $this->codeLength > $max) {
            throw new InvalidPolicyException(
                sprintf('Code length for %s must be between %d and %d.', $this->codeKind->value, $min, $max),
            );
        }
    }

    private function assertLifetime(): void
    {
        if ($this->ttlSeconds < 1 || $this->ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidPolicyException('ttlSeconds must be between 1 and ' . self::MAX_TTL_SECONDS . '.');
        }

        if ($this->maxAttempts < 1 || $this->maxAttempts > self::STORED_ATTEMPTS_MAX) {
            throw new InvalidPolicyException('maxAttempts must be between 1 and ' . self::STORED_ATTEMPTS_MAX . ', the largest value its storage holds.');
        }

        if ($this->verificationFailureBudget < $this->maxAttempts) {
            throw new InvalidPolicyException('verificationFailureBudget must be at least maxAttempts.');
        }

        if ($this->failureBudgetWindowSeconds < 1 || $this->failureBudgetWindowSeconds > self::MAX_FAILURE_WINDOW_SECONDS) {
            throw new InvalidPolicyException(
                'failureBudgetWindowSeconds must be between 1 and ' . self::MAX_FAILURE_WINDOW_SECONDS . '.',
            );
        }
    }

    /**
     * @param array<mixed> $schedule
     *
     * @return non-empty-list<int>
     */
    private function validatedCooldown(array $schedule): array
    {
        if ($schedule === [] || !array_is_list($schedule)) {
            throw new InvalidPolicyException('resendCooldownSchedule must be a non-empty list.');
        }

        $steps = [];
        $previous = 0;

        foreach ($schedule as $step) {
            if (!is_int($step) || $step < 1) {
                throw new InvalidPolicyException('Every cooldown step must be a positive integer.');
            }

            if ($step < $previous) {
                throw new InvalidPolicyException('Cooldown steps must not decrease.');
            }

            $steps[] = $step;
            $previous = $step;
        }

        if ($previous > self::MAX_COOLDOWN_SECONDS) {
            throw new InvalidPolicyException('The last cooldown step exceeds ' . self::MAX_COOLDOWN_SECONDS . ' seconds.');
        }

        if ($this->resendCooldownWindowSeconds < $previous) {
            throw new InvalidPolicyException('resendCooldownWindowSeconds must be at least the last cooldown step.');
        }

        return $steps;
    }

    private function assertReleases(): void
    {
        if ($this->maxReleasesPerWindow < 0) {
            throw new InvalidPolicyException('maxReleasesPerWindow cannot be negative.');
        }

        if ($this->eligibilityNeutral && $this->maxReleasesPerWindow !== 0) {
            throw new InvalidPolicyException('An eligibility-neutral policy requires maxReleasesPerWindow = 0.');
        }
    }

    /**
     * @param array<mixed> $limits
     *
     * @return array<int, int>
     */
    private function validatedIssuanceLimits(array $limits): array
    {
        if ($limits === []) {
            throw new InvalidPolicyException('Issuance limits must not be empty; replace the throttle to disable it.');
        }

        $validated = [];

        foreach ($limits as $window => $allowed) {
            if (!is_int($window) || $window < 1 || !is_int($allowed) || $allowed < 1) {
                throw new InvalidPolicyException('Issuance limits map a positive window to a positive allowance.');
            }

            $validated[$window] = $allowed;
        }

        return $validated;
    }
}
