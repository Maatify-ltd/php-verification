<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\ValueObject\FlowId;

/**
 * A live flow already exists and the requested mode does not replace it, so no flow was started.
 *
 * It is the neutral refusal for every live state, including a flow reserved for consumption, so it never reveals
 * whether a code was issued.
 */
final readonly class AlreadyActiveDTO implements StartOutcomeInterface, IssueOutcomeInterface, JsonSerializable
{
    /**
     * @param FlowId|null $currentFlowId The live flow that blocked the start, when the library can name it.
     */
    public function __construct(public ?FlowId $currentFlowId = null) {}

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'currentFlowId' => $this->currentFlowId,
        ];
    }
}
