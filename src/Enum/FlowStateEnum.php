<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * Lifecycle state of one verification flow.
 *
 * The backing value is the representation stored in the issuance ledger (`schema/README.md`), so a value never changes
 * spelling between code and storage. A flow is live while it is `open`, `active` or `consuming`: live flows hold the
 * single active slot and count against `maxLiveFlows`; every other state is terminal and holds no slot. A flow whose
 * time is up stays in its live state until an operation on its scope, or the purge, records the end.
 */
enum FlowStateEnum: string
{
    /**
     * Started, and no code is accepted for it: it is not prepared yet, was prepared without a code, or its code was
     * used by an immediate consumption under an eligibility-neutral policy, which does not end the flow.
     */
    case Open = 'open';

    /** A code was issued for it and `verify` can accept that code. */
    case Active = 'active';

    /**
     * Its code was verified and the consumption is reserved for the consumer's transaction. It exists only under
     * {@see ConsumeModeEnum::TransactionalConsume}.
     */
    case Consuming = 'consuming';

    /** Ended by a verified code. */
    case Consumed = 'consumed';

    /** Ended because its lifetime passed. */
    case Expired = 'expired';

    /** Ended because it used all of its attempts. */
    case Exhausted = 'exhausted';

    /** Ended because a newer flow of the scope replaced it. */
    case Superseded = 'superseded';

    /** Ended by `invalidateAllFor`. */
    case Invalidated = 'invalidated';

    /**
     * Ended because the consumer released its issuance after a failed delivery, or because `issue` started it and
     * could not issue its code.
     */
    case Released = 'released';

    /** Ended because its reservation ran out before it was finalized or released. It is never restored to `active`. */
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
