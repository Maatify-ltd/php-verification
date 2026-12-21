<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Contract\ErasableIssuanceThrottleInterface;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * A replacement throttle that allows everything, holds actor data and can erase it (or fail to).
 */
final class ErasableThrottle implements ErasableIssuanceThrottleInterface
{
    /** @var list<string> The `type:id` pairs erased, in call order. */
    public array $erased = [];

    public function __construct(private readonly bool $failing = false) {}

    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void {}

    public function eraseActor(ActorType $actorType, string $actorId): void
    {
        $this->erased[] = $actorType->value . ':' . $actorId;

        if ($this->failing) {
            throw new VerificationInfrastructureException('The throttle store is down.');
        }
    }
}
