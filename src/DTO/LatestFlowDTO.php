<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use Maatify\Verification\ValueObject\FlowId;

/**
 * The newest flow of one scope as shown by `latestFlow`, ended or not.
 *
 * Eligibility-neutral by shape: it never says whether a code exists or was issued, nor whether the flow is reserved,
 * and a flow that is neither live nor exhausted carries no reason for its end (consumed, expired, replaced,
 * invalidated and released flows look alike). It decides nothing: only `verify` accepts or refuses a code.
 */
final readonly class LatestFlowDTO implements JsonSerializable
{
    /**
     * Whether the flow used all of its own attempts. It is about this flow only: the scope's shared guess budget is
     * {@see FlowViewDTO::$exhausted}, and a flow that ended another way with attempts left is not exhausted.
     */
    public bool $exhausted;

    /**
     * @param FlowId $flowId The newest flow of the scope.
     * @param DateTimeImmutable $startedAt When the flow started.
     * @param DateTimeImmutable $expiresAt When the flow expires, or would have expired had it not ended earlier.
     * @param int $flowAttemptsRemaining Attempts left on the flow, or left when it ended; never negative.
     * @param bool $live Whether the flow was live at the time of the read, by the rules of `inspect`.
     *
     * @throws InvalidValueException When the attempts remaining are negative.
     */
    public function __construct(
        public FlowId $flowId,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $expiresAt,
        public int $flowAttemptsRemaining,
        public bool $live,
    ) {
        if ($flowAttemptsRemaining < 0) {
            throw new InvalidValueException('Flow attempts remaining cannot be negative.');
        }

        $this->exhausted = $flowAttemptsRemaining === 0;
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
            'startedAt' => $this->startedAt,
            'expiresAt' => $this->expiresAt,
            'flowAttemptsRemaining' => $this->flowAttemptsRemaining,
            'live' => $this->live,
            'exhausted' => $this->exhausted,
        ];
    }
}
