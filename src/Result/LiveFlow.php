<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use Maatify\Verification\Value\FlowId;

/**
 * One live flow as shown by `inspect`. It never says whether a code exists, and a reserved (`consuming`) flow
 * looks like any other live flow.
 */
final readonly class LiveFlow
{
    /**
     * @param FlowId $flowId The flow.
     * @param DateTimeImmutable $expiresAt When the flow expires.
     * @param int $flowAttemptsRemaining Attempts left on the flow; never negative.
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
}
