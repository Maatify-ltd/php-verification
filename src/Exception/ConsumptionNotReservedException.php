<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\Conflict\ConflictMaatifyException;

/**
 * `finalizeConsumption` changed nothing: the flow is no longer reserved under this reservation (already finalized or
 * released, invalidated, erased, or the reservation or the flow is past its end). The consumer must roll back its own
 * transaction (fail closed).
 */
final class ConsumptionNotReservedException extends ConflictMaatifyException implements VerificationExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::CONFLICT;
    }
}
