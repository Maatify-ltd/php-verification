<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\Contract\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Result\FlowView;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\VerificationPurpose;
use RuntimeException;

/** A cache with a defect of its own (not an outage): every call throws a plain `RuntimeException`. */
final class DefectiveReadCache implements VerificationReadCacheInterface
{
    public int $calls = 0;

    public function beginRead(ActorKey $actor): ReadToken
    {
        throw $this->defect();
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowView
    {
        throw $this->defect();
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowView $view, int $ttlSeconds): bool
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
