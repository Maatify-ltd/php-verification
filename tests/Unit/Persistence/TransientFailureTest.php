<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Persistence;

use Maatify\Verification\Repository\Pdo\TransientFailure;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TypeError;

/**
 * Only a storage failure the server rolled back is classified retryable, identified by the MariaDB/MySQL driver code
 * (the SQLSTATE class alone is too broad to prove it).
 */
final class TransientFailureTest extends TestCase
{
    /** @param array<int, mixed>|null $info */
    private static function pdo(?array $info): PDOException
    {
        $failure = new PDOException('storage failure');
        $failure->errorInfo = $info;

        return $failure;
    }

    private static function connection(bool $inTransaction = false): PDO
    {
        $pdo = new PDO('sqlite::memory:');

        if ($inTransaction) {
            $pdo->beginTransaction();
        }

        return $pdo;
    }

    public function testADeadlockAndALockWaitTimeoutAreClassified(): void
    {
        self::assertTrue(TransientFailure::matches(self::pdo(['40001', 1213, 'Deadlock found when trying to get lock']), self::connection()));
        self::assertTrue(TransientFailure::matches(self::pdo(['HY000', 1205, 'Lock wait timeout exceeded']), self::connection()));
        self::assertTrue(TransientFailure::matches(self::pdo(['HY000', '1205', 'the driver may report it as a string']), self::connection()));
    }

    public function testEverythingElseIsNotClassified(): void
    {
        foreach ([
            self::pdo(null),
            self::pdo([]),
            self::pdo(['HY000']),
            self::pdo(['40001']),
            self::pdo(['40001', 'not a code']),
            self::pdo(['23000', 1062, 'Duplicate entry']),
            self::pdo(['42S02', 1146, 'Table does not exist']),
            self::pdo(['HY000', 2006, 'MySQL server has gone away']),
            self::pdo(['HY000', 1205.0, 'a float is not a driver code']),
            new RuntimeException('no PDO here'),
            new TypeError('a defect'),
        ] as $failure) {
            self::assertFalse(TransientFailure::matches($failure, self::connection()), $failure::class . ' ' . $failure->getMessage());
        }
    }

    /** The server rolls back only the statement on a lock wait timeout: an open transaction keeps its earlier work. */
    public function testALockWaitTimeoutIsClassifiedOnlyWhenNoTransactionIsStillOpen(): void
    {
        $timeout = self::pdo(['HY000', 1205, 'Lock wait timeout exceeded']);
        $deadlock = self::pdo(['40001', 1213, 'Deadlock found when trying to get lock']);

        self::assertTrue(TransientFailure::matches($timeout, self::connection(false)));
        self::assertFalse(TransientFailure::matches($timeout, self::connection(true)), 'The consumer must roll its own transaction back first.');
        self::assertTrue(TransientFailure::matches($deadlock, self::connection(true)), 'A deadlock rolls the whole transaction back, whoever owns it.');
    }
}
