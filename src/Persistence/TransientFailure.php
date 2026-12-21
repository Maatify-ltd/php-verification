<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use PDOException;
use Throwable;

/**
 * Recognizes the storage failures for which the server itself has rolled the work back and that are worth a rerun.
 *
 * Only two MariaDB/MySQL driver codes are classified, each by its documented meaning: 1213 (a deadlock was found, the
 * transaction was chosen as the victim and rolled back) and 1205 (a lock wait timed out). Any other storage failure
 * (a missing table, a constraint violation, a lost connection whose outcome is unknown) is not classified here and
 * is never reported as retryable: it propagates unchanged.
 *
 * @internal
 */
final class TransientFailure
{
    private const int DEADLOCK = 1213;

    private const int LOCK_WAIT_TIMEOUT = 1205;

    private function __construct() {}

    public static function matches(Throwable $failure): bool
    {
        if (!$failure instanceof PDOException) {
            return false;
        }

        $driverCode = $failure->errorInfo[1] ?? null;

        return in_array(is_string($driverCode) && ctype_digit($driverCode) ? (int) $driverCode : $driverCode, [self::DEADLOCK, self::LOCK_WAIT_TIMEOUT], true);
    }
}
