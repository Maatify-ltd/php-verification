<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * How a successful `verify` consumes the code. The consumer chooses explicitly.
 */
enum ConsumeMode: string
{
    /** The code is consumed finally inside `verify`. This is the default. */
    case ImmediateConsume = 'immediate_consume';

    /**
     * `verify` reserves the flow (`consuming`) and returns a {@see \Maatify\Verification\Result\ConsumeReservation};
     * consumption becomes final only through `finalizeConsumption` inside the consumer's own transaction.
     * Failed attempts and the guess budget are never rolled back with the consumer in either mode.
     */
    case TransactionalConsume = 'transactional_consume';
}
