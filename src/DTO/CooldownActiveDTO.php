<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\ValueObject\FlowId;

/**
 * The resend cooldown has not elapsed, so no flow was started and nothing was issued.
 *
 * This is the "do not send" signal. The cooldown is part of the core and stays active whatever throttle is
 * configured.
 */
final readonly class CooldownActiveDTO implements StartOutcomeInterface, IssueOutcomeInterface, JsonSerializable
{
    /** Seconds until a new flow can start; never negative. */
    public int $retryAfterSeconds;

    /**
     * @param int $retryAfterSeconds Seconds until a new flow can start; never negative (a smaller value is raised to 0).
     * @param FlowId|null $currentFlowId The current live flow, when one exists and the library can name it.
     */
    public function __construct(int $retryAfterSeconds, public ?FlowId $currentFlowId = null)
    {
        $this->retryAfterSeconds = max(0, $retryAfterSeconds);
    }

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'retryAfterSeconds' => $this->retryAfterSeconds,
            'currentFlowId' => $this->currentFlowId,
        ];
    }
}
