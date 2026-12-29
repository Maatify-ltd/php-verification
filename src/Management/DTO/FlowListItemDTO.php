<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\DTO;

use DateTimeImmutable;
use JsonSerializable;
use Maatify\Verification\Management\Enum\FlowStatusEnum;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * One flow in a management listing. It carries no code, fingerprint or reservation proof. Its status can show that
 * the flow had a code ({@see \Maatify\Verification\Management\Enum\FlowStatusEnum}), so it is for the operator only.
 * It decides nothing: only `verify` accepts or refuses a code.
 */
final readonly class FlowListItemDTO implements JsonSerializable
{
    /** Attempts left on the flow, or left when it ended. */
    public int $flowAttemptsRemaining;

    /**
     * @param FlowId $flowId The flow.
     * @param ActorKey $actor Whose flow it is.
     * @param VerificationPurpose $purpose What it verifies.
     * @param FlowStatusEnum $status What it is at the time of the read.
     * @param DateTimeImmutable $startedAt When the flow started.
     * @param DateTimeImmutable $expiresAt When the flow expires, or would have expired had it not ended earlier.
     * @param ?DateTimeImmutable $endedAt When its end was recorded; `null` while no write has recorded one, which a
     *     flow that reads as expired may still be.
     * @param int $flowAttemptsUsed Attempts used on the flow.
     * @param int $maxAttempts Attempts the flow was started with.
     */
    public function __construct(
        public FlowId $flowId,
        public ActorKey $actor,
        public VerificationPurpose $purpose,
        public FlowStatusEnum $status,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $endedAt,
        public int $flowAttemptsUsed,
        public int $maxAttempts,
    ) {
        $this->flowAttemptsRemaining = max(0, $maxAttempts - $flowAttemptsUsed);
    }

    /**
     * @return array{flowId: FlowId, actorType: string, actorId: string, purpose: string, status: string, startedAt: DateTimeImmutable, expiresAt: DateTimeImmutable, endedAt: ?DateTimeImmutable, flowAttemptsUsed: int, maxAttempts: int, flowAttemptsRemaining: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'flowId' => $this->flowId,
            'actorType' => $this->actor->type->value,
            'actorId' => $this->actor->id,
            'purpose' => $this->purpose->value,
            'status' => $this->status->value,
            'startedAt' => $this->startedAt,
            'expiresAt' => $this->expiresAt,
            'endedAt' => $this->endedAt,
            'flowAttemptsUsed' => $this->flowAttemptsUsed,
            'maxAttempts' => $this->maxAttempts,
            'flowAttemptsRemaining' => $this->flowAttemptsRemaining,
        ];
    }
}
