<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * The flow the code belongs to has expired.
 */
final class VerificationCodeExpiredException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
