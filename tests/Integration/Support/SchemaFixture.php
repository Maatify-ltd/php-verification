<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

use PDO;
use RuntimeException;

/** Installs and removes the package schema on the disposable Integration database. */
final class SchemaFixture
{
    public const string SCOPES = 'maa_verification_scopes';
    public const string LEDGER = 'maa_verification_issuance_ledger';
    public const string CODES = 'maa_verification_codes';

    /** Drops any previous copy, then applies the shipped schema file exactly as a host would. */
    public static function install(PDO $pdo): void
    {
        self::drop($pdo);

        $sql = file_get_contents(self::file());
        if ($sql === false) {
            throw new RuntimeException('The schema file is unreadable.');
        }

        $pdo->exec($sql);
    }

    public static function drop(PDO $pdo): void
    {
        foreach ([self::CODES, self::LEDGER, self::SCOPES] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }

    public static function file(): string
    {
        return dirname(__DIR__, 3) . '/schema/001_verification_tables.sql';
    }
}
