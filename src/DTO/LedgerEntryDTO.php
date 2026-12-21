<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;
use Maatify\Verification\Enum\FlowStateEnum;

/**
 * What the cooldown ladder needs of one ledger row: when the flow was created and how it stands.
 *
 * @internal
 */
final readonly class LedgerEntryDTO implements JsonSerializable
{
    public function __construct(
        public int $id,
        public DateTimeImmutable $createdAt,
        public FlowStateEnum $state,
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
            'createdAt' => $this->createdAt,
            'state' => $this->state,
        ];
    }
}
