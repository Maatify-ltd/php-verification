<?php

declare(strict_types=1);

namespace Maatify\Verification\Config;

use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * The explicit set of policies, keyed by `(actor type, purpose)`.
 *
 * The same purpose may carry different rules for different actor types. A pair that is not registered fails
 * closed: there is no implicit default and no fallback on the purpose alone. A consumer registers the same policy
 * for several actor types explicitly.
 */
final readonly class VerificationPolicyRegistry
{
    /** @var array<string, VerificationPolicy> */
    private array $policies;

    /**
     * @param list<VerificationPolicy> $policies The policies to register.
     *
     * @throws InvalidPolicyException When two policies share the same pair.
     */
    public function __construct(array $policies)
    {
        $indexed = [];

        foreach ($policies as $policy) {
            $key = self::key($policy->actorType, $policy->purpose);

            if (isset($indexed[$key])) {
                throw new InvalidPolicyException('A policy is already registered for this actor type and purpose.');
            }

            $indexed[$key] = $policy;
        }

        $this->policies = $indexed;
    }

    /**
     * Whether a policy is registered for the pair.
     */
    public function has(ActorType $actorType, VerificationPurpose $purpose): bool
    {
        return isset($this->policies[self::key($actorType, $purpose)]);
    }

    /**
     * The policy of the pair.
     *
     * @throws PolicyNotRegisteredException When the pair is not registered.
     */
    public function get(ActorType $actorType, VerificationPurpose $purpose): VerificationPolicy
    {
        return $this->policies[self::key($actorType, $purpose)]
            ?? throw new PolicyNotRegisteredException('No policy is registered for this actor type and purpose.');
    }

    /**
     * @return list<VerificationPolicy> Every registered policy, in registration order.
     */
    public function all(): array
    {
        return array_values($this->policies);
    }

    private static function key(ActorType $actorType, VerificationPurpose $purpose): string
    {
        return strlen($actorType->value) . ':' . $actorType->value . ':' . $purpose->value;
    }
}
