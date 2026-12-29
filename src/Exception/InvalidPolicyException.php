<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * The configuration of the policies cannot be used:
 *
 * - a `VerificationPolicy` was built with a value outside its documented range, or with values that break a protection
 *   structurally (for example a cooldown window shorter than the ladder);
 * - a `VerificationPolicyRegistry` was given something that is not a policy, or two policies for one pair;
 * - the default actor type of an `ActorKeyFactory` has no policy in the registry it was given.
 *
 * A valid but permissive value is not refused: its strength is the consumer's choice.
 */
final class InvalidPolicyException extends InvalidArgumentMaatifyException implements VerificationExceptionInterface {}
