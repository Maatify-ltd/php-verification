<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract;

use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Optional read-acceleration cache for `inspect` with `ReadConsistencyEnum::Cached`. Nothing requires it.
 *
 * The database is the only source of truth. The library never reads this cache to decide anything (start, issue,
 * verify, cooldown, ladder, floor or guess budget); no secret, fingerprint or code is stored in it. A cache that
 * cannot answer throws a {@see VerificationInfrastructureException} from any method; the library swallows and logs
 * that one and the operation continues from the database. Any other throwable is not an outage of the cache (it is
 * a defect in the cache or a failure the library cannot classify). On a read (`get`, `beginRead`, `put`) it is not
 * hidden and reaches the caller; the drop after a write (`invalidateActor`) runs when the work is already final, so
 * whatever it throws is logged and never replaces a committed result or the error being propagated. The cache
 * key and generation are built from {@see ActorKey::canonical()}.
 *
 * An implementation conforms only if `put` is an atomic compare-and-set on the actor generation (for example a
 * Lua script or WATCH in Redis). An implementation that cannot offer that is not conformant and must not be used
 * for `Cached` reads.
 */
interface VerificationReadCacheInterface
{
    /**
     * Observes the actor's current generation before a database read starts.
     */
    public function beginRead(ActorKey $actor): ReadToken;

    /**
     * Returns a cached view, or `null` on a miss. A missing entry is never an error.
     */
    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO;

    /**
     * Stores a view only if the actor's generation still equals the token's, atomically.
     *
     * @param ReadToken $token The token obtained before the database read.
     * @param VerificationPurpose $purpose The purpose the view is for.
     * @param FlowViewDTO $view The view that was read.
     * @param int $ttlSeconds Positive lifetime, the ceiling on how stale the entry can become.
     *
     * @return bool `true` when stored; `false` when nothing was, because the generation moved or the implementation does
     *              not accept the lifetime.
     */
    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool;

    /**
     * Raises the actor's generation and drops all of its entries, for every purpose. Called after the commit of
     * any write that changes what `inspect` would show, and after erasure.
     */
    public function invalidateActor(ActorKey $actor): void;
}
