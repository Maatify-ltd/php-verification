<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * The submitted code is not valid. It is also the neutral result when the scope has no live flow, the flow has no
 * code, is reserved for consumption, or ended in any way but its expiry or its attempt limit, so the outcome never
 * reveals which.
 */
final class InvalidVerificationCodeException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
