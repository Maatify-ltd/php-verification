<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\RateLimit\TooManyRequestsMaatifyException;
use Throwable;

/**
 * A limit refused the attempt. Carries how long the caller should wait.
 *
 * Thrown by an {@see \Maatify\Verification\Contract\IssuanceThrottleInterface} implementation when its limit is
 * reached, and (as {@see VerificationBudgetExhaustedException}) by `verify` when the guess budget is exhausted. A
 * throttle backend that merely fails throws {@see VerificationInfrastructureException} instead.
 */
class VerificationRateLimitedException extends TooManyRequestsMaatifyException implements VerificationExceptionInterface
{
    /** Seconds until a retry can succeed; never negative. */
    public readonly int $retryAfterSeconds;

    /**
     * @param int $retryAfterSeconds Seconds until a retry can succeed; a negative value is raised to 0.
     */
    public function __construct(
        int $retryAfterSeconds,
        string $message = 'Too many verification attempts.',
        ?Throwable $previous = null,
    ) {
        $this->retryAfterSeconds = max(0, $retryAfterSeconds);

        parent::__construct(
            message: $message,
            previous: $previous,
            meta: ['retry_after_seconds' => $this->retryAfterSeconds],
        );
    }
}
