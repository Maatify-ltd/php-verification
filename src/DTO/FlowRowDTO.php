<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;
use Maatify\Verification\Enum\FlowStateEnum;

/**
 * One `maa_verification_issuance_ledger` row (one per flow), as the repositories read it.
 *
 * Fields map to columns by snake_case (`scopeId` is `scope_id`). `consumeToken` is the reservation proof and a
 * secret: it never leaves this object in JSON, `var_dump` or logs. `activeSlot` is 1 while the flow is live and
 * `null` otherwise; `endedAt`, `codeId`, `consumeUntil` and `budgetMark` are `null` until the flow reaches the state
 * that sets them (the database CHECK constraints keep the group consistent). The JSON shows every field except
 * `consumeToken`.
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

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [...$this->jsonSerialize(), 'consumeToken' => $this->consumeToken === null ? null : '[redacted]'];
    }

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
