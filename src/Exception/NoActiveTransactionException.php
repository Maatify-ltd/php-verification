<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * An operation that joins the consumer transaction was called without an open transaction. Nothing was executed.
 */
final class NoActiveTransactionException extends BusinessRuleMaatifyException implements VerificationExceptionInterface
{
    protected function defaultIsSafe(): bool
    {
        return false;
    }
}
