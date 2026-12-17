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

    public function testSkipLockedIsSupported(): void
    {
        $pdo = IntegrationDatabase::connect();
        $pdo->exec('DROP TABLE IF EXISTS `verification_probe`');
        $pdo->exec('CREATE TABLE `verification_probe` (`id` INT PRIMARY KEY) ENGINE=InnoDB');

        try {
            $pdo->exec('INSERT INTO `verification_probe` (`id`) VALUES (1)');
            $pdo->beginTransaction();
            $rows = $pdo->query('SELECT `id` FROM `verification_probe` FOR UPDATE SKIP LOCKED');
            self::assertNotFalse($rows);
            self::assertSame([1], array_map(static fn(mixed $id): int => (int) (is_scalar($id) ? $id : 0), $rows->fetchAll(\PDO::FETCH_COLUMN)));
            $pdo->commit();
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS `verification_probe`');
        }
    }
}
