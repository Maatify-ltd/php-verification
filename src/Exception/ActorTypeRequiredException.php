<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * No actor type was given and no default actor type is configured, so the actor cannot be resolved. The library
 * fails closed instead of guessing a type.
 */
final class ActorTypeRequiredException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
