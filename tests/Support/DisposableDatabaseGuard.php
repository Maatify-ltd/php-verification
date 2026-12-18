<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use RuntimeException;

/**
 * Decides whether a database connection is provably the disposable instance
 * provisioned by `scripts/with-integration-db.sh`. The destructive test setup
 * calls this before its first DROP and refuses everything else.
 *
 * A connection is accepted only when ALL hold:
 *  - the DSN is exactly the canonical shape
 *    `mysql:host=<loopback>;port=<port>;dbname=verification_integration;charset=utf8mb4`
 *    (any duplicate key, `unix_socket`, extra parameter or reordering is refused);
 *  - the user is `verification_it`;
 *  - the instance contains the marker database `maatify_it_<run token>`, which
 *    the orchestrator creates only inside the disposable instance.
 */
final class DisposableDatabaseGuard
{
    public const DATABASE = 'verification_integration';
    public const USER = 'verification_it';

    /** @param list<string> $visibleDatabases result of SHOW DATABASES for the connection */
    public static function assertDisposable(string $dsn, string $user, ?string $runToken, array $visibleDatabases): void
    {
        // The DSN must be exactly one canonical shape, so the validated fields are the
        // very fields PDO interprets: no duplicate keys, no unix_socket or other
        // parameters, no reordering, no surrounding characters.
        if (preg_match('/\Amysql:host=(127\.0\.0\.1|::1|localhost);port=([0-9]{1,5});dbname=' . self::DATABASE . ';charset=utf8mb4\z/D', $dsn, $parts) !== 1) {
            throw self::refuse('the DSN is not the single canonical loopback shape mysql:host=<loopback>;port=<port>;dbname=' . self::DATABASE . ';charset=utf8mb4');
        }
        if ((int) $parts[2] < 1 || (int) $parts[2] > 65535) {
            throw self::refuse('the DSN port is out of range');
        }
        if ($user !== self::USER) {
            throw self::refuse('the user is not ' . self::USER);
        }
        if ($runToken === null || preg_match('/^[0-9a-f]{16}$/', $runToken) !== 1) {
            throw self::refuse('VERIFICATION_INTEGRATION_RUN_TOKEN is missing or malformed');
        }
        if (!in_array('maatify_it_' . $runToken, $visibleDatabases, true)) {
            throw self::refuse('the run marker database is absent, so this is not the disposable instance of this run');
        }
    }

    private static function refuse(string $reason): RuntimeException
    {
        return new RuntimeException('Refusing to run destructive Integration tests: ' . $reason . '.');
    }
}
