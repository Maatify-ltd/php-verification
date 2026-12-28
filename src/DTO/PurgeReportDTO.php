<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\Exception\InvalidValueException;

/**
 * Result of one run of the periodic purge: what it changed and what it deleted.
 */
final readonly class PurgeReportDTO implements JsonSerializable
{
    /**
     * @param int $flowsExpired Live flows (`open` or `active`) past their expiry that were ended `expired`.
     * @param int $reservationsUnconfirmed Reservations (`consuming`) past their end that became `consume_unconfirmed`.
     * @param int $flowsDeleted Ended flows deleted from the ledger.
     * @param int $codesDeleted Code rows deleted with them; a flow prepared without a code has one too.
     * @param int $scopesDeleted Scope rows deleted once nothing referred to them and their budget window was over.
     *
     * @throws InvalidValueException When any count is negative.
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

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'flowsExpired' => $this->flowsExpired,
            'reservationsUnconfirmed' => $this->reservationsUnconfirmed,
            'flowsDeleted' => $this->flowsDeleted,
            'codesDeleted' => $this->codesDeleted,
            'scopesDeleted' => $this->scopesDeleted,
        ];
    }
}
