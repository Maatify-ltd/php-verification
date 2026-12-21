<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Unsupported\UnsupportedOperationMaatifyException;

/**
 * An optional capability was asked for while its prerequisite is not installed: a Redis bridge was constructed
 * without `ext-redis` (for the phpredis bridge) or without `predis/predis` (for the Predis bridge).
 *
 * The prerequisite is never a requirement of the library, so nothing else is affected; install it or do not use the
 * Redis layer. It is not retryable.
 */
final class CapabilityUnavailableException extends UnsupportedOperationMaatifyException implements VerificationExceptionInterface {}
