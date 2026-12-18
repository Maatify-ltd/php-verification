<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use DateTimeImmutable;
use Maatify\Verification\Enum\FlowState;

/**
 * One `verification_issuance_ledger` row.
 *
 * @internal
 */
final readonly class FlowRow
{
    public function __construct(
        public int $id,
        public int $scopeId,
        public FlowState $state,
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
}
