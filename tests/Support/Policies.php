<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * The policies the engine tests share. Numbers are small and distinct so a wrong one is visible in a result.
 */
final class Policies
{
    private function __construct() {}

    /**
     * `customer` / `email_verification`: six-digit OTP, 600 s life, 3 attempts, budget 5 per 1 h, cooldown
     * 60/120/300 s inside a 1 h window, one release allowed per window, default issuance limits.
     *
     * @param list<int> $schedule
     * @param array<int, int>|null $limits
     */
    public static function email(
        int $maxReleases = 1,
        array $schedule = [60, 120, 300],
        ?array $limits = null,
        int $maxAttempts = 3,
        int $budget = 5,
        CodeKindEnum $kind = CodeKindEnum::Otp,
        int $length = 6,
    ): VerificationPolicy {
        return new VerificationPolicy(
            actorType: new ActorType('customer'),
            purpose: new VerificationPurpose('email_verification'),
            codeKind: $kind,
            codeLength: $length,
            ttlSeconds: 600,
            maxAttempts: $maxAttempts,
            verificationFailureBudget: $budget,
            failureBudgetWindowSeconds: 3600,
            resendCooldownSchedule: $schedule,
            resendCooldownWindowSeconds: 3600,
            maxReleasesPerWindow: $maxReleases,
            issuanceLimits: $limits ?? VerificationPolicy::DEFAULT_ISSUANCE_LIMITS,
        );
    }

    /**
     * `customer` / `password_reset`: the eligibility-neutral one (no releases).
     *
     * @param array<int, int>|null $limits
     */
    public static function reset(?array $limits = null, int $maxAttempts = 3, int $budget = 5): VerificationPolicy
    {
        return new VerificationPolicy(
            actorType: new ActorType('customer'),
            purpose: new VerificationPurpose('password_reset'),
            codeKind: CodeKindEnum::Otp,
            codeLength: 6,
            ttlSeconds: 600,
            maxAttempts: $maxAttempts,
            verificationFailureBudget: $budget,
            failureBudgetWindowSeconds: 3600,
            resendCooldownSchedule: [60],
            resendCooldownWindowSeconds: 3600,
            maxReleasesPerWindow: 0,
            eligibilityNeutral: true,
            issuanceLimits: $limits ?? VerificationPolicy::DEFAULT_ISSUANCE_LIMITS,
        );
    }
}
