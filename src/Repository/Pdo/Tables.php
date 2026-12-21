<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

/**
 * Physical table names of the shipped schema (`schema/001_verification_tables.sql`).
 *
 * @internal
 */
final class Tables
{
    public const string SCOPES = 'maa_verification_scopes';
    public const string LEDGER = 'maa_verification_issuance_ledger';
    public const string CODES = 'maa_verification_codes';

    private function __construct() {}
}
