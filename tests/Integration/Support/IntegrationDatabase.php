<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

use Maatify\Verification\Tests\Support\DisposableDatabaseGuard;
use PDO;
use RuntimeException;

/** Opens the Integration connection, but only to a database proven disposable. */
final class IntegrationDatabase
{
    /**
     * @param class-string<PDO> $class The connection class; a test subclass may inject faults.
     */
    public static function connect(string $class = PDO::class): PDO
    {
        $dsn = self::requiredEnv('VERIFICATION_INTEGRATION_DB_DSN');
        $user = self::requiredEnv('VERIFICATION_INTEGRATION_DB_USER');

        $pdo = new $class($dsn, $user, self::requiredEnv('VERIFICATION_INTEGRATION_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $databases = [];
        $statement = $pdo->query('SHOW DATABASES');
        if ($statement !== false) {
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $database) {
                if (is_string($database)) {
                    $databases[] = $database;
                }
            }
        }

        $token = getenv('VERIFICATION_INTEGRATION_RUN_TOKEN');
        DisposableDatabaseGuard::assertDisposable($dsn, $user, $token === false ? null : $token, $databases);

        return $pdo;
    }

    private static function requiredEnv(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException(
                $name . ' is not set. Run the Integration suite through `composer test:integration`.',
            );
        }

        return $value;
    }
}
