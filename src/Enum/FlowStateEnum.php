<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * Lifecycle state of one verification flow.
 *
 * The backing value is the representation stored in the issuance ledger (`schema/README.md`), so a value
 * never changes spelling between code and storage. A flow is live while it is `open`, `active` or
 * `consuming`: live flows hold the single active slot and count against `maxLiveFlows`; every other state is
 * terminal and holds no slot. `consuming` exists only under {@see ConsumeModeEnum::TransactionalConsume}.
 * `consume_unconfirmed` is terminal and is never restored to `active`. Under an eligibility-neutral policy an
 * immediate consumption does not end the flow as `consumed`: the flow returns to `open`, in which no code is
 * accepted, and ends later like any other flow.
 */
enum FlowStateEnum: string
{
    case Open = 'open';
    case Active = 'active';
    case Consuming = 'consuming';
    case Consumed = 'consumed';
    case Expired = 'expired';
    case Exhausted = 'exhausted';
    case Superseded = 'superseded';
    case Invalidated = 'invalidated';
    case Released = 'released';
    case ConsumeUnconfirmed = 'consume_unconfirmed';

    /**
     * Whether the flow still counts as live (`open`, `active` or `consuming`).
     */
    public function isLive(): bool
    {
        return match ($this) {
            self::Open, self::Active, self::Consuming => true,
            default => false,
        };
    }

    /**
     * Whether the state is terminal. A terminal flow is never revived, never accepts a code and holds no slot.
     */
    public function isTerminal(): bool
    {
        return !$this->isLive();
    }

    /**
     * Whether a flow in this state holds the active slot. It equals {@see self::isLive()} by the database
     * invariant `(state IN ('open','active','consuming')) = (active_slot IS NOT NULL)`.
     */
    public function holdsActiveSlot(): bool
    {
        return $this->isLive();
    }
}
