<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract;

use Maatify\Verification\Result\FlowView;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\VerificationPurpose;

/**
 * Optional read-acceleration cache for `inspect` with `ReadConsistency::Cached`. Nothing requires it.
 *
 * The database is the only source of truth. The library never reads this cache to decide anything (start, issue,
 * verify, cooldown, ladder, floor or guess budget); no secret, fingerprint or code is stored in it. Every failure
 * of any method is swallowed and logged by the library and the operation continues from the database. The cache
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
    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowView;

    /**
     * Stores a view only if the actor's generation still equals the token's, atomically.
     *
     * @param ReadToken $token The token obtained before the database read.
     * @param VerificationPurpose $purpose The purpose the view is for.
     * @param FlowView $view The view that was read.
     * @param int $ttlSeconds Positive lifetime, the ceiling on how stale the entry can become.
     *
     * @return bool `true` when stored; `false` when the generation moved and the entry was refused.
     */
    public function put(ReadToken $token, VerificationPurpose $purpose, FlowView $view, int $ttlSeconds): bool;

    /**
     * Raises the actor's generation and drops all of its entries, for every purpose. Called after the commit of
     * any write that changes what `inspect` would show, and after erasure.
     */
    public function invalidateActor(ActorKey $actor): void;
}
