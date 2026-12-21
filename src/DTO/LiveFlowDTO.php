<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use Maatify\Verification\ValueObject\FlowId;

/**
 * One live flow as shown by `inspect`. It never says whether a code exists, and a reserved (`consuming`) flow
 * looks like any other live flow.
 */
final readonly class LiveFlowDTO implements JsonSerializable
{
    /**
     * @param FlowId $flowId The live flow.
     * @param DateTimeImmutable $expiresAt When the flow expires.
     * @param int $flowAttemptsRemaining Attempts left on the flow; never negative.
     *
     * @throws InvalidValueException When the attempts remaining are negative.
     */
    public function __construct(
        public FlowId $flowId,
        public DateTimeImmutable $expiresAt,
        public int $flowAttemptsRemaining,
    ) {
        if ($flowAttemptsRemaining < 0) {
            throw new InvalidValueException('Flow attempts remaining cannot be negative.');
        }
    }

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
            'flowAttemptsRemaining' => $this->flowAttemptsRemaining,
        ];
    }
}
