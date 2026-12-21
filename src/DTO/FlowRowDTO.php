<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;
use Maatify\Verification\Enum\FlowStateEnum;

/**
 * One `verification_issuance_ledger` row.
 *
 * @internal
 */
final readonly class FlowRowDTO implements JsonSerializable
{
    public function __construct(
        public int $id,
        public int $scopeId,
        public FlowStateEnum $state,
        public ?int $activeSlot,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $endedAt,
        public int $flowAttempts,
        public int $maxAttempts,
        public ?int $codeId,
        public ?string $consumeToken,
        public ?DateTimeImmutable $consumeUntil,
        public ?int $budgetMark,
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
            'scopeId' => $this->scopeId,
            'state' => $this->state,
            'activeSlot' => $this->activeSlot,
            'createdAt' => $this->createdAt,
            'expiresAt' => $this->expiresAt,
            'endedAt' => $this->endedAt,
            'flowAttempts' => $this->flowAttempts,
            'maxAttempts' => $this->maxAttempts,
            'codeId' => $this->codeId,
            'consumeUntil' => $this->consumeUntil,
            'budgetMark' => $this->budgetMark,
        ];
    }
}
