<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * The submitted code is not valid. It is also the neutral result for a flow that is not live, has no code yet, or is reserved for consumption, so the outcome never reveals which.
 */
final class InvalidVerificationCodeException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
