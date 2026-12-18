<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * An actor type, actor id, purpose or flow id does not match its documented format. Nothing is normalized silently.
 */
final class InvalidIdentifierException extends InvalidArgumentMaatifyException implements VerificationExceptionInterface {}
