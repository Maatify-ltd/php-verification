<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

use Maatify\Verification\Exception\InvalidValueException;

/**
 * Result of `invalidateAllFor`.
 */
final readonly class InvalidationReport
{
    /**
     * @param int $flowsInvalidated Number of live flows that were invalidated; never negative.
     * @param bool $cacheCleanupFailed Whether dropping the actor's cached views after commit failed. The flows are
     *                                 invalidated either way; the cache TTL bounds the staleness.
     */
    public function __construct(
        public int $flowsInvalidated,
        public bool $cacheCleanupFailed = false,
    ) {
        if ($flowsInvalidated < 0) {
            throw new InvalidValueException('The number of invalidated flows cannot be negative.');
        }
    }
}
