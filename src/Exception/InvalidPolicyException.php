<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * A VerificationPolicy was built with values that would weaken or break a protection (for example a cooldown window shorter than the ladder).
 */
final class InvalidPolicyException extends InvalidArgumentMaatifyException implements VerificationExceptionInterface {}
