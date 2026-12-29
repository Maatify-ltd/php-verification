<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Throwable;

/**
 * An infrastructure or configuration failure the library classifies: a deadlock, a snapshot conflict, a lock wait timeout in a
 * library-owned transaction, a scope purged while it was being created, a key that cannot be used
 * ({@see VerificationKeyUnavailableException}), or a throttle or cache backend that cannot answer or whose reply the
 * library does not accept. Any other storage error, a commit whose outcome is unknown included, keeps its own type.
 *
 * The operation rolled back or its outcome is treated conservatively (see each operation); nothing is charged to
 * the guess budget for it. A throttle or cache whose backend cannot answer throws this (or a subclass) so the
 * engine can tell a backend that is down from a programming error; the throttle then fails closed and the cache
 * fails open.
 *
 * Retryable is a classification, not a default: a deadlock, a snapshot conflict, or a lock wait timeout in a
 * library-owned transaction (the work was rolled back, so nothing is half-done), and a scope purged while it was being
 * created are retryable; a reply the library does not accept is not (see {@see self::permanent()}). An error the
 * library cannot classify is not converted into this class at all.
 */
class VerificationInfrastructureException extends SystemMaatifyException implements VerificationExceptionInterface
{
    /**
     * An infrastructure failure a rerun cannot be expected to fix: a backend reply the library does not accept, a
     * rejected script, a corrupt cache entry. Retryable is reserved for a classified operational condition (a
     * deadlock, a snapshot conflict, a lock wait timeout in a library-owned transaction, a scope purged while it was being created).
     */
    public static function permanent(string $message, ?Throwable $previous = null): self
    {
        return new self($message, previous: $previous, isRetryableOverride: false);
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }

    protected function defaultHttpStatus(): int
    {
        return 503;
    }

    protected function defaultIsRetryable(): bool
    {
        return true;
    }
}
