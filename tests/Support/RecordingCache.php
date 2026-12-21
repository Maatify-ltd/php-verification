<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * A read cache that stores nothing and records which actors were dropped, optionally failing to drop.
 */
final class RecordingCache implements VerificationReadCacheInterface
{
    /** @var list<string> The canonical keys of the actors dropped, in call order. */
    public array $dropped = [];

    public function __construct(private readonly bool $failing = false) {}

    public function beginRead(ActorKey $actor): ReadToken
    {
        return new ReadToken($actor, '1');
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        return null;
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        return false;
    }

    public function invalidateActor(ActorKey $actor): void
    {
        $this->dropped[] = $actor->canonical();

        if ($this->failing) {
            throw new VerificationInfrastructureException('The cache is down.');
        }
    }
}
