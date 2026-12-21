<?php

declare(strict_types=1);

namespace Maatify\Verification\Factory;

use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\Exception\ActorTypeRequiredException;
use Maatify\Verification\Exception\InvalidIdentifierException;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Config\VerificationPolicyRegistry;

/**
 * Resolves the optional actor type (design D11) into an explicit {@see ActorKey} before any operation is called.
 *
 * Every operation of {@see \Maatify\Verification\Service\VerificationServiceInterface} takes an explicit `ActorKey`, so
 * the core always works with an explicit type and the stored row always carries it; a default is never stored. This
 * factory is the single place where a configured default actor type is applied. It is a pure resolver, not a
 * second engine: it reads nothing and writes nothing.
 *
 * A default type is safe only when every consumer shares one id space; a consumer with separate id spaces passes
 * its type explicitly. With no type given and no default, it fails closed.
 */
final readonly class ActorKeyFactory
{
    /**
     * @param ActorType|null $defaultActorType The default actor type, or `null` for none.
     * @param VerificationPolicyRegistry|null $registry When given together with a default, the default must be
     *                                                  registered in at least one policy.
     *
     * @throws InvalidPolicyException When a default is given with a registry that has no policy for it.
     */
    public function __construct(
        private ?ActorType $defaultActorType = null,
        ?VerificationPolicyRegistry $registry = null,
    ) {
        if ($defaultActorType !== null && $registry !== null) {
            foreach ($registry->all() as $policy) {
                if ($policy->actorType->equals($defaultActorType)) {
                    return;
                }
            }

            throw new InvalidPolicyException('The default actor type is not registered in any policy.');
        }
    }

    /**
     * Builds the explicit actor key.
     *
     * @param string $actorId The actor id in its documented format.
     * @param ActorType|null $actorType The actor type, or `null` to use the default.
     *
     * @throws ActorTypeRequiredException When no type is given and no default is configured.
     * @throws InvalidIdentifierException When the id is invalid.
     */
    public function make(string $actorId, ?ActorType $actorType = null): ActorKey
    {
        $type = $actorType ?? $this->defaultActorType
            ?? throw new ActorTypeRequiredException('No actor type was given and no default actor type is configured.');

        return new ActorKey($type, $actorId);
    }
}
