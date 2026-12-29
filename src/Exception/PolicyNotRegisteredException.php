<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * No policy is registered for the requested (actor type, purpose) pair. The library fails closed: there is no implicit
 * default and no fallback on the purpose alone.
 */
final class PolicyNotRegisteredException extends BusinessRuleMaatifyException implements VerificationExceptionInterface
{
    protected function defaultIsSafe(): bool
    {
        return false;
    }
}
