<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

use DateTimeImmutable;
use LogicException;

/**
 * Read-only, eligibility-neutral view of the live flows of one scope.
 *
 * The live flows are a list so the contract does not change when more than one live flow is allowed; in this
 * contract version it holds at most one. The view deliberately says nothing about whether a code exists, was
 * issued or was materialized: a flow that has a code and a flow that never will look the same, and a reserved
 * (`consuming`) flow is reported as live. The view never decides anything; a cached copy may lag by the cache TTL
 * and must not feed a protection key.
 */
final readonly class FlowView
{
    /**
     * @param list<LiveFlow> $liveFlows The live flows, oldest first; empty when none; at most one in this version.
     * @param bool $exhausted Whether the scope's shared guess budget is currently exhausted.
     * @param DateTimeImmutable|null $nextStartAllowedAt Earliest time a new flow can start, or `null` when one can
     *                                                   start now.
     */
    public function __construct(
        public array $liveFlows,
        public bool $exhausted,
        public ?DateTimeImmutable $nextStartAllowedAt,
    ) {
        if (count($liveFlows) > 1) {
            throw new LogicException('This contract version allows at most one live flow.');
        }
    }

    /**
     * Whether at least one live flow exists.
     */
    public function isLive(): bool
    {
        return $this->liveFlows !== [];
    }
}
