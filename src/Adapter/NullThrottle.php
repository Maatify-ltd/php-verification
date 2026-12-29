<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter;

use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Turns the issuance throttle off.
 *
 * Only that layer: the escalating cooldown, its floor and the guess budget live in the core and keep working.
 * Passing this replaces the built-in table-backed throttle, so there is no double counting.
 */
final readonly class NullThrottle implements IssuanceThrottleInterface
{
    /** Allows every call and records nothing. */
    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void {}
}
