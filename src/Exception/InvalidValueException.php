<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * A value handed to the library is outside its contract: a constructor or configuration argument (a Redis prefix, a
 * batch size, a reservation length, a connection setting), or a field of a value object (a negative count, an empty
 * token, a list that is not dense).
 *
 * It is a defect in the host's wiring or in an implementation of one of the library's interfaces, never a runtime
 * condition: it is not retryable and carries no secret.
 */
final class InvalidValueException extends InvalidArgumentMaatifyException implements VerificationExceptionInterface {}
