<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use Maatify\Verification\Exception\InvalidValueException;
use ArrayIterator;
use DateTimeImmutable;
use IteratorAggregate;
use JsonSerializable;

/**
 * Read-only, eligibility-neutral view of the live flows of one scope.
 *
 * The live flows are a list so the contract does not change when more than one live flow is allowed; in this
 * contract version it holds at most one. The view deliberately says nothing about whether a code exists, was
 * issued or was materialized: a flow that has a code and a flow that never will look the same, and a reserved
 * (`consuming`) flow is reported as live. The view never decides anything; a cached copy may lag by the cache TTL
 * and must not feed a protection key.
 *
 * @implements IteratorAggregate<int, LiveFlowDTO>
 */
final readonly class FlowViewDTO implements IteratorAggregate, JsonSerializable
{
    /** @var list<LiveFlowDTO> */
    public array $liveFlows;

    /**
     * @param array<mixed> $liveFlows The live flows, oldest first; empty when none; at most one in this version.
     * @param bool $exhausted Whether the scope's shared guess budget is currently exhausted.
     * @param DateTimeImmutable|null $nextStartAllowedAt When the resend cooldown of the scope ends, or `null` when it
     *                                                   holds nothing back now. It speaks for the cooldown only: a
     *                                                   start can still be refused by the issuance throttle, or
     *                                                   answered `AlreadyActiveDTO` for a live flow.
     *
     * @throws InvalidValueException When `$liveFlows` is not a dense list or holds anything other than `LiveFlowDTO` values.
     */
    public function __construct(
        array $liveFlows,
        public bool $exhausted,
        public ?DateTimeImmutable $nextStartAllowedAt,
    ) {
        if (!array_is_list($liveFlows)) {
            throw new InvalidValueException('Live flows must be a dense list.');
        }

        $validated = [];

        foreach ($liveFlows as $flow) {
            if (!$flow instanceof LiveFlowDTO) {
                throw new InvalidValueException('Every live flow must be a LiveFlowDTO.');
            }

            $validated[] = $flow;
        }

        if (count($liveFlows) > 1) {
            throw new InvalidValueException('This contract version allows at most one live flow.');
        }

        $this->liveFlows = $validated;
    }

    /**
     * Whether at least one live flow exists.
     */
    public function isLive(): bool
    {
        return $this->liveFlows !== [];
    }

    /**
     * Iterates the live flows only (the collection this view holds); `exhausted` and `nextStartAllowedAt` stay
     * properties of the view and are not elements of the iteration.
     *
     * @return ArrayIterator<int, LiveFlowDTO>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->liveFlows);
    }

    /**
     * The public representation: exactly the properties of the view.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'liveFlows' => $this->liveFlows,
            'exhausted' => $this->exhausted,
            'nextStartAllowedAt' => $this->nextStartAllowedAt,
        ];
    }
}
