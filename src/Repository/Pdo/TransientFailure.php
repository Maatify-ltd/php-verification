<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

use PDO;
use PDOException;
use Throwable;

/**
 * Recognizes the storage failures after which a rerun is meaningful because no half-done work is left behind.
 *
 * Only two MariaDB/MySQL driver codes are classified, each by its documented meaning and by who owns the transaction:
 * 1213 (a deadlock was found; the server rolled the whole transaction back, whoever owns it) and 1205 (a lock wait
 * timed out). By default the server rolls back only the statement that timed out (`innodb_rollback_on_timeout` is
 * off), so a transaction that is still open keeps its earlier changes: a 1205 is a rerunnable failure only when no
 * transaction is open any more (a library-owned transaction was rolled back by the runner), and never inside the
 * consumer's transaction, which only the consumer can roll back. Any other storage failure (a missing table, a
 * constraint violation, a lost connection whose outcome is unknown) is not classified here and is never reported as
 * retryable: it propagates unchanged.
 *
 * @internal
 */
final class TransientFailure
{
    private const int DEADLOCK = 1213;

    private const int LOCK_WAIT_TIMEOUT = 1205;

    private function __construct() {}

    public static function matches(Throwable $failure, PDO $pdo): bool
    {
        if (!$failure instanceof PDOException) {
            return false;
        }

        $driverCode = $failure->errorInfo[1] ?? null;
        $code = is_string($driverCode) && ctype_digit($driverCode) ? (int) $driverCode : $driverCode;

        return match ($code) {
            self::DEADLOCK => true,
            self::LOCK_WAIT_TIMEOUT => !$pdo->inTransaction(),
            default => false,
        };
    }
}
