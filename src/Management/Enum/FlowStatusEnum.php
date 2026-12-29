<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Enum;

/**
 * What a flow is at the time of a management read.
 *
 * It is not the stored state. A row past its time stays live in storage until a write ends it, so the status is
 * worked out from the row and the clock: such a flow reads as {@see self::Expired}, and a reservation that ran out
 * reads as {@see self::ConsumeUnconfirmed}. The two stored states that wait for a code (`open`, `active`) are one
 * status, {@see self::Pending}, so that no read tells whether a code was issued for a flow.
 */
enum FlowStatusEnum: string
{
    /**
     * Waiting for a code to be checked. Under an eligibility-neutral policy a flow stays here after an immediate
     * success, because nothing may tell the outcome apart.
     */
    case Pending = 'pending';

    /** Reserved by a `TransactionalConsume` verification whose reservation is still running. */
    case Reserved = 'reserved';

    case Consumed = 'consumed';

    case Expired = 'expired';

    /** The flow used all of its own attempts. */
    case Exhausted = 'exhausted';

    case Superseded = 'superseded';

    case Invalidated = 'invalidated';

    case Released = 'released';

    /** A reservation ended without a confirmation. */
    case ConsumeUnconfirmed = 'consume_unconfirmed';
}
