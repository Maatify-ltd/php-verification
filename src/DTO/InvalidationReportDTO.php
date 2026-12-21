<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\Exception\InvalidValueException;

/**
 * Result of `invalidateAllFor`.
 */
final readonly class InvalidationReportDTO implements JsonSerializable
{
    /**
     * @param int $flowsInvalidated Number of live flows that were invalidated; never negative.
     * @param bool $cacheCleanupFailed Whether dropping the actor's cached views after commit failed. The flows are
     *                                 invalidated either way; the cache TTL bounds the staleness.
     *
     * @throws InvalidValueException When the number of invalidated flows is negative.
     */
    public function __construct(
        public int $flowsInvalidated,
        public bool $cacheCleanupFailed = false,
    ) {
        if ($flowsInvalidated < 0) {
            throw new InvalidValueException('The number of invalidated flows cannot be negative.');
        }
    }

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'flowsInvalidated' => $this->flowsInvalidated,
            'cacheCleanupFailed' => $this->cacheCleanupFailed,
        ];
    }
}
