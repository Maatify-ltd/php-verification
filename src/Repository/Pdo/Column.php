<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

use Maatify\Verification\Exception\VerificationInternalException;
use DateTimeImmutable;
use SensitiveParameter;

/**
 * Typed reads from a fetched row. A value of the wrong shape means the stored data or the schema is not what
 * the library installed, which is a storage fault, never a caller error.
 *
 * @internal
 */
final class Column
{
    private function __construct() {}

    /**
     * Normalizes what `PDOStatement::fetch()` returned: `null` when there is no row, the row otherwise.
     *
     * @return array<mixed>|null
     */
    public static function row(#[SensitiveParameter] mixed $fetched): ?array
    {
        if ($fetched === false) {
            return null;
        }

        return is_array($fetched) ? $fetched : throw new VerificationInternalException('The database returned a row of an unexpected shape.');
    }

    /** @param array<mixed> $row */
    public static function int(#[SensitiveParameter] array $row, string $name): int
    {
        $value = self::value($row, $name);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/\A(?:0|[1-9]\d{0,18})\z/', $value) === 1 && (string) (int) $value === $value) {
            return (int) $value;
        }

        throw self::fault($name);
    }

    /** @param array<mixed> $row */
    public static function nullableInt(#[SensitiveParameter] array $row, string $name): ?int
    {
        return self::value($row, $name) === null ? null : self::int($row, $name);
    }

    /** @param array<mixed> $row */
    public static function string(#[SensitiveParameter] array $row, string $name): string
    {
        $value = self::value($row, $name);

        return is_string($value) ? $value : throw self::fault($name);
    }

    /** @param array<mixed> $row */
    public static function nullableString(#[SensitiveParameter] array $row, string $name): ?string
    {
        return self::value($row, $name) === null ? null : self::string($row, $name);
    }

    /** @param array<mixed> $row */
    public static function time(#[SensitiveParameter] array $row, string $name): DateTimeImmutable
    {
        return Timestamp::fromStorage(self::string($row, $name));
    }

    /** @param array<mixed> $row */
    public static function nullableTime(#[SensitiveParameter] array $row, string $name): ?DateTimeImmutable
    {
        return self::value($row, $name) === null ? null : self::time($row, $name);
    }

    /** @param array<mixed> $row */
    private static function value(#[SensitiveParameter] array $row, string $name): mixed
    {
        return array_key_exists($name, $row) ? $row[$name] : throw self::fault($name);
    }

    private static function fault(string $name): VerificationInternalException
    {
        return new VerificationInternalException('Stored column `' . $name . '` is missing or has an unexpected shape.');
    }
}
