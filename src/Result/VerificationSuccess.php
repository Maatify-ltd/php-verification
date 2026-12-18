<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

use Maatify\Verification\Value\FlowId;

/**
 * A code was verified. Every failure is an exception; this is the only success result of `verify`.
 */
final readonly class VerificationSuccess
{
    /**
     * @param FlowId $flowId The verified flow.
     * @param ConsumeReservation|null $reservation Present only under `ConsumeMode::TransactionalConsume`, where the
     *                                             flow is reserved and not yet consumed; `null` under
     *                                             `ConsumeMode::ImmediateConsume`, where it is already consumed.
     */
    public function __construct(
        public FlowId $flowId,
        public ?ConsumeReservation $reservation = null,
    ) {}

    /**
     * Whether consumption is still pending and the consumer must finalize or release it.
     */
    public function isReserved(): bool
    {
        return $this->reservation !== null;
    }
}
