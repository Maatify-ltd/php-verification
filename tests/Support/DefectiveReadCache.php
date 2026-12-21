<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;
use RuntimeException;

/** A cache with a defect of its own (not an outage): every call throws a plain `RuntimeException`. */
final class DefectiveReadCache implements VerificationReadCacheInterface
{
    public int $calls = 0;

    public function beginRead(ActorKey $actor): ReadToken
    {
        throw $this->defect();
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        throw $this->defect();
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        throw $this->defect();
    }

    public function invalidateActor(ActorKey $actor): void
    {
        throw $this->defect();
    }

    private function defect(): RuntimeException
    {
        ++$this->calls;

        return new RuntimeException('a defect in the cache');
    }
}
