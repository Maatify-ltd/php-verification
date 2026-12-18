<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

use Maatify\Verification\Enum\ErasureStatus;

/**
 * Per-component result of `eraseActor`.
 *
 * Erasure reaches three components: the library's database tables, the optional read cache and the issuance
 * throttle. Complete erasure is claimed only when every component is clear; the operation is idempotent and a
 * failed component can be retried. Data held outside these components (logs, backups) is outside the library.
 */
final readonly class ErasureReport
{
    /**
     * @param ErasureStatus $database The library's tables.
     * @param ErasureStatus $cache The optional read cache.
     * @param ErasureStatus $throttle The issuance throttle; `NotErasable` when it holds actor data but cannot erase.
     */
    public function __construct(
        public ErasureStatus $database,
        public ErasureStatus $cache,
        public ErasureStatus $throttle,
    ) {}

    /**
     * Whether every component is `Erased` or `NotApplicable`.
     */
    public function isComplete(): bool
    {
        return $this->database->isClear() && $this->cache->isClear() && $this->throttle->isClear();
    }
}
