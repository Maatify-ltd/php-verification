<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;
use Maatify\Verification\ValueObject\FlowId;

/**
 * A flow was started (state `open`) and no code exists yet.
 *
 * `materialize` turns the flow into an issued code. The flow expires at `expiresAt`, measured from the moment it
 * started, not from the moment a code is issued.
 */
final readonly class StartedDTO implements StartOutcomeInterface, JsonSerializable
{
    /**
     * @param FlowId $flowId The new flow.
     * @param DateTimeImmutable $expiresAt When the flow expires.
     */
    public function __construct(
        public FlowId $flowId,
        public DateTimeImmutable $expiresAt,
    ) {}

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'flowId' => $this->flowId,
            'expiresAt' => $this->expiresAt,
        ];
    }
}
