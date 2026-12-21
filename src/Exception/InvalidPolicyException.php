<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * A VerificationPolicy was built with values that break a protection structurally (for example a cooldown window shorter than the ladder). A valid but permissive value is not refused: its strength is the consumer's choice.
 */
final class InvalidPolicyException extends InvalidArgumentMaatifyException implements VerificationExceptionInterface {}
