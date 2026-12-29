<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\Enum\ErasureStatusEnum;

/**
 * Per-component result of `eraseActor`.
 *
 * Erasure reaches three components: the library's database tables, the optional read cache and the issuance throttle.
 * Complete erasure is claimed only when every component is clear; the operation is idempotent and a `Failed` component
 * can be retried, with no promise that the retry succeeds. `NotErasable` is not changed by a retry: that throttle's
 * data is the consumer's to erase. Data held outside these components (logs, backups) is outside the library.
 */
final readonly class ErasureReportDTO implements JsonSerializable
{
    /**
     * @param ErasureStatusEnum $database The library's tables; `Failed` when rows stayed locked by another transaction.
     * @param ErasureStatusEnum $cache The optional read cache.
     * @param ErasureStatusEnum $throttle The issuance throttle; `NotErasable` when it holds actor data but cannot erase.
     */
    public function __construct(
        public ErasureStatusEnum $database,
        public ErasureStatusEnum $cache,
        public ErasureStatusEnum $throttle,
    ) {}

    /**
     * Whether every component is `Erased` or `NotApplicable`.
     */
    public function isComplete(): bool
    {
        return $this->database->isClear() && $this->cache->isClear() && $this->throttle->isClear();
    }

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'database' => $this->database,
            'cache' => $this->cache,
            'throttle' => $this->throttle,
        ];
    }
}
