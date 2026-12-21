<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;

/**
 * The library or its storage behaved outside the contract: a state that cannot occur under the scope lock, or a row,
 * timestamp or reply whose shape the library did not write.
 *
 * It is a defect or a corrupted store, not a transient outage: it is not retryable, nothing is retried, and the
 * operation rolled back. It carries no code, key or derived key material.
 */
final class VerificationInternalException extends SystemMaatifyException implements VerificationExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
