<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\Conflict\ConflictMaatifyException;

/**
 * The flow expired, or no longer exists, before a code could be materialized for it.
 */
final class ReservationExpiredException extends ConflictMaatifyException implements VerificationExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::CONFLICT;
    }
}
