<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use DateTimeImmutable;
use Maatify\Verification\Enum\FlowState;

/**
 * What the cooldown ladder needs of one ledger row: when the flow was created and how it stands.
 *
 * @internal
 */
final readonly class LedgerEntry
{
    public function __construct(
        public int $id,
        public DateTimeImmutable $createdAt,
        public FlowState $state,
    ) {}
}
