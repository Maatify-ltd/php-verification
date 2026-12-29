<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

use PDO;
use PDOException;
use Throwable;

/**
 * Recognizes the storage failures after which a rerun is meaningful because no half-done work is left behind.
 *
 * Only three MariaDB driver codes are classified, each by its documented meaning and by who owns the transaction:
 * 1213 (a deadlock was found; the server rolled the whole transaction back, whoever owns it), 1020 (a snapshot
 * conflict: with `innodb_snapshot_isolation` on, the row to lock was changed by another session after the
 * transaction's snapshot was opened; the server rolled the whole transaction back here too) and 1205 (a lock wait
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

    private const int SNAPSHOT_CONFLICT = 1020;

    private function __construct() {}

    /**
     * Whether the failure is one of the classified ones. `$pdo` is the connection it happened on: a lock wait timeout
     * is one only while no transaction is open there.
     */
    public static function matches(Throwable $failure, PDO $pdo): bool
    {
        return match (self::driverCode($failure)) {
            self::DEADLOCK, self::SNAPSHOT_CONFLICT => true,
            self::LOCK_WAIT_TIMEOUT => !$pdo->inTransaction(),
            default => false,
        };
    }

    /**
     * Whether the failure is a snapshot conflict, which a new transaction does not meet again unless yet another
     * session writes in between. The transaction runner replays deadlocks only, so the owner reruns this one.
     */
    public static function isSnapshotConflict(Throwable $failure): bool
    {
        return self::driverCode($failure) === self::SNAPSHOT_CONFLICT;
    }

    private static function driverCode(Throwable $failure): mixed
    {
        $code = $failure instanceof PDOException ? $failure->errorInfo[1] ?? null : null;

        return is_string($code) && ctype_digit($code) ? (int) $code : $code;
    }
}
