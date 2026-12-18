<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

use DateTimeImmutable;
use Maatify\Verification\Value\FlowId;

/**
 * A flow was started (state `open`) and no code exists yet.
 *
 * `materialize` turns the flow into an issued code. The flow expires at `expiresAt`, measured from the moment it
 * started, not from the moment a code is issued.
 */
final readonly class Started implements StartOutcome
{
    /**
     * @param FlowId $flowId The new flow.
     * @param DateTimeImmutable $expiresAt When the flow expires.
     */
    public function __construct(
        public FlowId $flowId,
        public DateTimeImmutable $expiresAt,
    ) {}
}
