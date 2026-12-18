<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration;

use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Environment qualification: the pinned MariaDB 11.4 service provides the
 * capabilities the approved design relies on (InnoDB row locking, CHECK
 * enforcement, binary collation, SKIP LOCKED). This is not schema or engine
 * behavior; those are verified by their own stages.
 */
final class DatabaseCapabilityTest extends TestCase
{
    public function testTheServiceIsMariaDb114(): void
    {
        $version = IntegrationDatabase::connect()->query('SELECT VERSION()');
        self::assertNotFalse($version);
        self::assertStringStartsWith('11.4.', (string) $version->fetchColumn());
    }

    public function testCheckConstraintsAreEnforcedAndBinaryCollationIsCaseSensitive(): void
    {
        $pdo = IntegrationDatabase::connect();
        $pdo->exec('DROP TABLE IF EXISTS `verification_probe`');
        $pdo->exec(
            'CREATE TABLE `verification_probe` ('
            . '`actor` VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, '
            . '`slot` TINYINT NULL, `state` VARCHAR(8) NOT NULL, '
            . 'UNIQUE KEY `uq_slot` (`actor`, `slot`), '
            . 'CONSTRAINT `chk_slot` CHECK ((`state` IN (\'open\') ) = (`slot` IS NOT NULL))'
            . ') ENGINE=InnoDB',
        );

        try {
            $pdo->exec("INSERT INTO `verification_probe` (`actor`, `slot`, `state`) VALUES ('A', 1, 'open'), ('a', 1, 'open')");
            $pdo->exec("INSERT INTO `verification_probe` (`actor`, `slot`, `state`) VALUES ('B', NULL, 'done')");

            $rejected = false;
            try {
                $pdo->exec("INSERT INTO `verification_probe` (`actor`, `slot`, `state`) VALUES ('C', NULL, 'open')");
            } catch (PDOException) {
                $rejected = true;
            }
            self::assertTrue($rejected, 'A state/slot combination violating the CHECK must be rejected.');

            $duplicate = false;
            try {
                $pdo->exec("INSERT INTO `verification_probe` (`actor`, `slot`, `state`) VALUES ('A', 1, 'open')");
            } catch (PDOException) {
                $duplicate = true;
            }
            self::assertTrue($duplicate, 'The unique slot key must reject a second active row for the same actor.');
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS `verification_probe`');
        }
    }

    public function testSkipLockedActuallySkipsRowsLockedByAnotherConnection(): void
    {
        $holder = IntegrationDatabase::connect();
        $reader = IntegrationDatabase::connect();
        $holder->exec('DROP TABLE IF EXISTS `verification_probe`');
        $holder->exec('CREATE TABLE `verification_probe` (`id` INT PRIMARY KEY) ENGINE=InnoDB');

        try {
            $holder->exec('INSERT INTO `verification_probe` (`id`) VALUES (1), (2)');
            // A broken SKIP LOCKED must fail fast instead of hanging the CI job.
            $reader->exec('SET SESSION innodb_lock_wait_timeout = 3');

            $holder->beginTransaction();
            self::assertSame([1], self::ids($holder, 'SELECT `id` FROM `verification_probe` WHERE `id` = 1 FOR UPDATE'));

            $reader->beginTransaction();
            $started = microtime(true);
            $visible = self::ids($reader, 'SELECT `id` FROM `verification_probe` ORDER BY `id` FOR UPDATE SKIP LOCKED');
            self::assertSame([2], $visible, 'The row locked by the other connection must be skipped, the free row returned.');
            self::assertLessThan(2.0, microtime(true) - $started, 'SKIP LOCKED must return promptly instead of waiting.');
            $reader->rollBack();

            $holder->commit();

            $reader->beginTransaction();
            self::assertSame([1, 2], self::ids($reader, 'SELECT `id` FROM `verification_probe` ORDER BY `id` FOR UPDATE SKIP LOCKED'), 'After the lock is released both rows are visible again.');
            $reader->rollBack();
        } finally {
            foreach ([$holder, $reader] as $connection) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
            }
            $holder->exec('DROP TABLE IF EXISTS `verification_probe`');
        }
    }

    /** @return list<int> */
    private static function ids(\PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return array_values(array_map(static fn(mixed $id): int => (int) (is_scalar($id) ? $id : 0), $statement->fetchAll(\PDO::FETCH_COLUMN)));
    }
}
