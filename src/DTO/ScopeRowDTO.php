<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;

/**
 * One `maa_verification_scopes` row: the lock row and the guess-budget counters of one `(actor type, actor id,
 * purpose)`. The effective failure count is `failureTotal - failureBase`; `failureWindowStartedAt` is `null` until a
 * failure opens the window. `actorId` identifies a person and is not part of the JSON, which shows `id`,
 * `actorType`, `purpose`, `latestFlowId` and `createdAt`.
 *
 * @internal
 */
final readonly class ScopeRowDTO implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $actorType,
        public string $actorId,
        public string $purpose,
        public ?int $latestFlowId,
        public int $failureTotal,
        public int $failureBase,
        public ?DateTimeImmutable $failureWindowStartedAt,
        public DateTimeImmutable $createdAt,
    ) {}

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'actorType' => $this->actorType,
            'purpose' => $this->purpose,
            'latestFlowId' => $this->latestFlowId,
            'createdAt' => $this->createdAt,
        ];
    }
}
