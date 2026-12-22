<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * How a successful `verify` consumes the code. The consumer chooses explicitly.
 */
enum ConsumeModeEnum: string
{
    /**
     * The code is consumed finally inside `verify`. This is the default. Under an eligibility-neutral policy the
     * flow outlives its code and goes on counting attempts (see `VerificationServiceInterface::verify`).
     */
    case ImmediateConsume = 'immediate_consume';

    /**
     * `verify` reserves the flow (`consuming`) and returns a {@see \Maatify\Verification\ValueObject\ConsumeReservation};
     * consumption becomes final only through `finalizeConsumption` inside the consumer's own transaction.
     * Failed attempts and the guess budget are never rolled back with the consumer in either mode.
     */
    case TransactionalConsume = 'transactional_consume';
}
