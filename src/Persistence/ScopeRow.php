<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use DateTimeImmutable;

/**
 * One `verification_scopes` row.
 *
 * @internal
 */
final readonly class ScopeRow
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
}
