<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Time-based limit on how often codes are issued for an actor and purpose. Replaceable.
 *
 * The contract binds every implementation, the built-in one and any consumer-supplied one:
 *
 * - a call consumes one attempt when it is allowed; there is no read-only call;
 * - what was consumed is not refunded when issuance fails afterwards; "not refunded" means after the attempt is
 *   committed (for the built-in table-backed throttle, when its ledger entry commits; for an external one, when
 *   `assertAllowed` returns);
 * - consumption is atomic: two concurrent calls cannot both pass if either exhausts the limit;
 * - a backend that cannot answer fails closed by throwing: a {@see VerificationInfrastructureException} (or another
 *   exception of this library) for a condition the implementation classifies, and otherwise whatever it cannot
 *   classify, unchanged. The engine neither converts nor swallows it: the issuance is refused and nothing is
 *   written. A consumer's own implementation may explicitly choose otherwise.
 *
 * A replacement throttle is called once, before the issuing transaction and outside any callback that can be
 * replayed, so a replayed transaction does not consume a second attempt. Replacing the throttle does not disable
 * the resend cooldown or the guess budget, which belong to the core.
 */
interface IssuanceThrottleInterface
{
    /**
     * Consumes one issuance attempt if allowed.
     *
     * @param ActorType $actorType The actor type.
     * @param string $actorId The actor id in its documented format.
     * @param VerificationPurpose $purpose The purpose that, with the actor, identifies the scope.
     *
     * @throws VerificationRateLimitedException When the limit is reached; carries `retryAfterSeconds`.
     */
    public function assertAllowed(
        ActorType $actorType,
        string $actorId,
        VerificationPurpose $purpose,
    ): void;
}
