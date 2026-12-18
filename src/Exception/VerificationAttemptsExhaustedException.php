<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * The flow reached its attempt limit.
 */
final class VerificationAttemptsExhaustedException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
