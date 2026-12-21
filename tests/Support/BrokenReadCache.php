<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

/** A read cache that throws on every call, the "broken" third of the off/on/broken parity. */
final class BrokenReadCache implements VerificationReadCacheInterface
{
    public int $calls = 0;

    public function beginRead(ActorKey $actor): ReadToken
    {
        throw $this->down();
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        throw $this->down();
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        throw $this->down();
    }

    public function invalidateActor(ActorKey $actor): void
    {
        throw $this->down();
    }

    private function down(): VerificationInfrastructureException
    {
        ++$this->calls;

        return new VerificationInfrastructureException('The cache is down.');
    }
}
