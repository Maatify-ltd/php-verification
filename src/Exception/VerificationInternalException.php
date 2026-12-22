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
 * It is a defect or a corrupted store, not a transient outage: it is not retryable and nothing is retried. It does
 * not tell by itself what happened to a transaction: it can be raised before any transaction began, inside one (a
 * transaction the library owns is then rolled back by its runner; with `Consumer` ownership the library never rolls
 * back, and the consumer rolls its own transaction back), or after a commit. It carries no code, key or derived key
 * material.
 */
final class VerificationInternalException extends SystemMaatifyException implements VerificationExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
