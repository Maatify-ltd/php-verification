<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Throwable;

/**
 * A fingerprint key required for the operation cannot be used.
 *
 * It is an infrastructure failure: the operation rolls back completely, charges nothing to the guess budget and
 * never accepts a code. The host should be alerted. Whether a rerun can help depends on why, and the two cases are
 * different instances:
 *
 * - `new VerificationKeyUnavailableException()` is a key that could not be supplied now (a key store that did not
 *   answer): temporary, so retryable.
 * - {@see self::invalid()} is a key or version that is wrong as configured (withdrawn, unknown, shorter than the
 *   minimum, a current version that is not valid): a rerun cannot fix it, so it is not retryable; the host fixes
 *   its provider.
 */
final class VerificationKeyUnavailableException extends VerificationInfrastructureException
{
    /** A key or key version that is invalid as configured; retrying the same call cannot succeed. */
    public static function invalid(string $message, ?Throwable $previous = null): self
    {
        return new self($message, previous: $previous, isRetryableOverride: false);
    }
}
