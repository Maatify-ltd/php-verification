<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\Conflict\ConflictMaatifyException;

/**
 * The flow expired, no longer exists, or was released before a code was issued for it, so it can no longer be prepared
 * (`materialize` or `prepareWithoutCode`), whether or not it was prepared before.
 */
final class ReservationExpiredException extends ConflictMaatifyException implements VerificationExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::CONFLICT;
    }
}
