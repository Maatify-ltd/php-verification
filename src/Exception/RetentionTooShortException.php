<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * The retention given to the purge is shorter than the longest counting window of the registered policies, so the
 * purge could delete records that the cooldown, the guess budget or the issuance limits still count. Nothing was
 * deleted.
 */
final class RetentionTooShortException extends BusinessRuleMaatifyException implements VerificationExceptionInterface
{
    protected function defaultIsSafe(): bool
    {
        return false;
    }
}
