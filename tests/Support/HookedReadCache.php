<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Closure;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Delegates to a real cache and runs a hook at chosen points, so a test can place a write exactly between the
 * database read and the put, or look at the database at the instant of an invalidation.
 */
final class HookedReadCache implements VerificationReadCacheInterface
{
    /** @var Closure(): void|null */
    public ?Closure $beforePut = null;

    /** @var Closure(ActorKey): void|null */
    public ?Closure $onInvalidate = null;

    /** @var Closure(): void|null */
    public ?Closure $onBegin = null;

    public function __construct(public readonly VerificationReadCacheInterface $inner) {}

    public function beginRead(ActorKey $actor): ReadToken
    {
        if ($this->onBegin !== null) {
            ($this->onBegin)();
        }

        return $this->inner->beginRead($actor);
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        return $this->inner->get($actor, $purpose);
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        if ($this->beforePut !== null) {
            ($this->beforePut)();
        }

        return $this->inner->put($token, $purpose, $view, $ttlSeconds);
    }

    public function invalidateActor(ActorKey $actor): void
    {
        $this->inner->invalidateActor($actor);

        if ($this->onInvalidate !== null) {
            ($this->onInvalidate)($actor);
        }
    }
}
