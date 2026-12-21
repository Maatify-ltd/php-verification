<?php

declare(strict_types=1);

namespace Maatify\Verification\Result;

use Maatify\Verification\Exception\InvalidValueException;

/**
 * Result of one run of the periodic purge: what it changed and what it deleted.
 */
final readonly class PurgeReport
{
    /**
     * @param int $flowsExpired Live flows (`open` or `active`) past their expiry that were ended `expired`.
     * @param int $reservationsUnconfirmed Reservations (`consuming`) past their end that became `consume_unconfirmed`.
     * @param int $flowsDeleted Ended flows deleted from the ledger.
     * @param int $codesDeleted Stored code fingerprints deleted with them.
     * @param int $scopesDeleted Scope rows deleted once nothing referred to them and their budget window was over.
     */
    public function __construct(
        public int $flowsExpired,
        public int $reservationsUnconfirmed,
        public int $flowsDeleted,
        public int $codesDeleted,
        public int $scopesDeleted,
    ) {
        if (min($flowsExpired, $reservationsUnconfirmed, $flowsDeleted, $codesDeleted, $scopesDeleted) < 0) {
            throw new InvalidValueException('A purge count cannot be negative.');
        }
    }
}
