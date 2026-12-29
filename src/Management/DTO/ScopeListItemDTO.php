<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\DTO;

use DateTimeImmutable;
use JsonSerializable;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * One scope, an actor and a purpose, in a management listing. The three guess-budget values are `null` when no
 * policy is registered for the pair, because only a policy says which failures still count.
 */
final readonly class ScopeListItemDTO implements JsonSerializable
{
    /**
     * @param ActorKey $actor The actor.
     * @param VerificationPurpose $purpose The purpose.
     * @param DateTimeImmutable $createdAt When the scope was first seen.
     * @param ?FlowId $latestFlowId The newest flow of the scope, which the purge or an erasure may have deleted
     *     since; `null` when it never had one.
     * @param bool $hasLiveFlow Whether a flow of the scope is pending or reserved at the time of the read.
     * @param ?int $failedAttempts Attempts counted in the running guess-budget window.
     * @param ?int $failureBudget Attempts the policy allows in one window.
     * @param ?bool $budgetExhausted Whether the budget is used up.
     */
    public function __construct(
        public ActorKey $actor,
        public VerificationPurpose $purpose,
        public DateTimeImmutable $createdAt,
        public ?FlowId $latestFlowId,
        public bool $hasLiveFlow,
        public ?int $failedAttempts,
        public ?int $failureBudget,
        public ?bool $budgetExhausted,
    ) {}

    /**
     * @return array{actorType: string, actorId: string, purpose: string, createdAt: DateTimeImmutable, latestFlowId: ?FlowId, hasLiveFlow: bool, failedAttempts: ?int, failureBudget: ?int, budgetExhausted: ?bool}
     */
    public function jsonSerialize(): array
    {
        return [
            'actorType' => $this->actor->type->value,
            'actorId' => $this->actor->id,
            'purpose' => $this->purpose->value,
            'createdAt' => $this->createdAt,
            'latestFlowId' => $this->latestFlowId,
            'hasLiveFlow' => $this->hasLiveFlow,
            'failedAttempts' => $this->failedAttempts,
            'failureBudget' => $this->failureBudget,
            'budgetExhausted' => $this->budgetExhausted,
        ];
    }
}
