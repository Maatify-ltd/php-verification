<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\Conflict\ConflictMaatifyException;
use Maatify\Verification\Exception\VerificationExceptionInterface;

/**
 * A scope row that was just created or found was gone when locking it: a purge deleted it in between.
 *
 * It is a conflict with a concurrent purge and is retryable. The engine re-runs a library-owned transaction a few
 * times; once those are used up, or in a consumer-owned transaction where nothing can be re-run, the caller sees a
 * retryable infrastructure error that carries this as its cause. It never reaches a consumer by itself.
 *
 * @internal
 */
final class ScopeVanishedException extends ConflictMaatifyException implements VerificationExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::CONFLICT;
    }

    protected function defaultIsRetryable(): bool
    {
        return true;
    }
}
