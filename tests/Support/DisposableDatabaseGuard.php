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
 *  - the DSN host is loopback;
 *  - the DSN database is `verification_integration`;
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
        if (preg_match('/[:;]host=([^;]+)/', $dsn, $host) !== 1 || !in_array($host[1], ['127.0.0.1', '::1', 'localhost'], true)) {
            throw self::refuse('the DSN host is not loopback');
        }
        if (preg_match('/[:;]dbname=([^;]+)/', $dsn, $name) !== 1 || $name[1] !== self::DATABASE) {
            throw self::refuse('the DSN database is not ' . self::DATABASE);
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
