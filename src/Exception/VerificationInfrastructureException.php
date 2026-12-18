<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;

/**
 * An infrastructure or configuration failure: a database error, a lock timeout, a failed or unknown commit, or a
 * throttle backend that cannot answer.
 *
 * The operation rolled back or its outcome is treated conservatively (see each operation); nothing is charged to
 * the guess budget for it. A throttle whose backend fails throws this (or a subclass) so it fails closed.
 */
class VerificationInfrastructureException extends SystemMaatifyException implements VerificationExceptionInterface
{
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
