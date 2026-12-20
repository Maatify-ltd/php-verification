<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use PDO;

/**
 * Detects a transaction that a test left open on its own connection. A library operation that returns while its
 * connection is still inside a transaction has leaked it: the next statement of the consumer would run inside a
 * transaction it never opened. The open transaction is rolled back here so one leaking test cannot poison the next.
 */
final class TransactionLeak
{
    /** @return bool True when any of the connections was inside a transaction (each is rolled back). */
    public static function rollBackAndReport(PDO ...$connections): bool
    {
        $leaked = false;

        foreach ($connections as $connection) {
            if ($connection->inTransaction()) {
                $leaked = true;
                $connection->rollBack();
            }
        }

        return $leaked;
    }
}
