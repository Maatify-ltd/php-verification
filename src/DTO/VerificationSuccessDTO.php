<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\ValueObject\FlowId;

/**
 * A code was verified. Every failure is an exception; this is the only success result of `verify`.
 */
final readonly class VerificationSuccessDTO implements JsonSerializable
{
    /**
     * @param FlowId $flowId The verified flow.
     * @param ConsumeReservation|null $reservation Present only under `ConsumeModeEnum::TransactionalConsume`, where the
     *                                             flow is reserved and not yet consumed; `null` under
     *                                             `ConsumeModeEnum::ImmediateConsume`, where the code is already
     *                                             consumed for good. The flow ends with it, except under an
     *                                             eligibility-neutral policy, where it stays live and goes on
     *                                             counting attempts.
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

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'flowId' => $this->flowId,
            'reservation' => $this->reservation,
        ];
    }
}
