<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration;

use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Proves, on the real database, that a wrong run token is refused before any DROP can happen. */
final class ForeignDatabaseProtectionTest extends TestCase
{
    public function testAnExistingProbeTableSurvivesAConnectionWithTheWrongRunToken(): void
    {
        $pdo = IntegrationDatabase::connect();
        $pdo->exec('DROP TABLE IF EXISTS `verification_probe`');
        $pdo->exec('CREATE TABLE `verification_probe` (`id` INT PRIMARY KEY)');
        $pdo->exec('INSERT INTO `verification_probe` (`id`) VALUES (7)');

        $realToken = getenv('VERIFICATION_INTEGRATION_RUN_TOKEN');
        putenv('VERIFICATION_INTEGRATION_RUN_TOKEN=fedcba9876543210');
        try {
            $refused = false;
            try {
                IntegrationDatabase::connect();
            } catch (RuntimeException) {
                $refused = true;
            }

            self::assertTrue($refused, 'A connection with the wrong run token must be refused');
            $stmt = $pdo->query('SELECT `id` FROM `verification_probe`');
            self::assertNotFalse($stmt);
            self::assertEquals(7, $stmt->fetchColumn());
        } finally {
            putenv($realToken === false ? 'VERIFICATION_INTEGRATION_RUN_TOKEN' : 'VERIFICATION_INTEGRATION_RUN_TOKEN=' . $realToken);
            $pdo->exec('DROP TABLE IF EXISTS `verification_probe`');
        }
    }
}
