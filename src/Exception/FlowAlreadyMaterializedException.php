<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\Conflict\ConflictMaatifyException;

/**
 * The flow was already prepared, with a code or without one; the exception does not say which. A flow is prepared
 * once, so repeating a preparation never issues a second secret, nor a first one after a preparation without a code.
 * A prepared flow that was since replaced, invalidated, exhausted or recorded as expired gets the exception of that
 * state instead.
 */
final class FlowAlreadyMaterializedException extends ConflictMaatifyException implements VerificationExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::CONFLICT;
    }
}
