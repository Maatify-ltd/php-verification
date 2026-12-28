<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\ValueObject\ActorType;

/**
 * Optional capability of a throttle that holds per-actor data outside the library's tables.
 *
 * `eraseActor` reports a throttle that holds actor data but does not implement this capability as `NotErasable`,
 * so the consumer knows data remains outside the database. Data keyed by an actor id is personal data.
 */
interface ErasableIssuanceThrottleInterface extends IssuanceThrottleInterface
{
    /**
     * Removes everything the throttle holds for the actor. It is idempotent: repeating it is harmless.
     *
     * @param ActorType $actorType The actor type.
     * @param string $actorId The actor id in its documented format.
     *
     * @throws VerificationInfrastructureException When the store cannot erase; the engine then reports the throttle
     *                                              as `Failed` and the erasure can be rerun. Any other throwable is
     *                                              treated the same way: the engine logs it and reports `Failed`,
     *                                              because the actor's rows are already deleted by then.
     */
    public function eraseActor(ActorType $actorType, string $actorId): void;
}
