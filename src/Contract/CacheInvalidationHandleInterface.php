<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract;

/**
 * Lets a consumer drop cached views after it has committed its own transaction.
 *
 * The library cannot know when a consumer's transaction commits, so `finalizeConsumption` returns this handle and
 * the consumer calls it after its commit. Calling it is optional: the cache TTL bounds staleness and the cache is
 * display-only. It never fails the caller; a cache failure is swallowed and logged.
 */
interface CacheInvalidationHandleInterface
{
    /**
     * Invalidates the actor's cached views. Idempotent.
     */
    public function invalidate(): void;
}
