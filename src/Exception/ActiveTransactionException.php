<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * An operation that requires a library-owned transaction was called while a transaction is already open on the
 * connection. Nothing was executed.
 */
final class ActiveTransactionException extends BusinessRuleMaatifyException implements VerificationExceptionInterface
{
    protected function defaultIsSafe(): bool
    {
        return false;
    }
}
