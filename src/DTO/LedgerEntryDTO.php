<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;
use Maatify\Verification\Enum\FlowStateEnum;

/**
 * What the cooldown ladder and the throttle windows need of one ledger row: its id, when the flow was created
 * (UTC) and the state it stands in. It carries no secret.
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
