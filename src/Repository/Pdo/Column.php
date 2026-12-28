<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

use Maatify\Verification\Exception\VerificationInternalException;
use BackedEnum;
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
     * Normalizes what `PDOStatement::fetchAll(PDO::FETCH_ASSOC)` returned into a list of rows keyed by column name.
     *
     * @return list<array<string, mixed>>
     *
     * @throws VerificationInternalException When the result is not a list of rows keyed by column name.
     */
    public static function rows(#[SensitiveParameter] mixed $fetched): array
    {
        if (!is_array($fetched)) {
            throw new VerificationInternalException('The database returned a result of an unexpected shape.');
        }

        $rows = [];

        foreach ($fetched as $each) {
            $row = self::row($each);
            $rows[] = $row ?? throw new VerificationInternalException('The database returned a row of an unexpected shape.');
        }

        return $rows;
    }

    /**
     * Normalizes what `PDOStatement::fetch()` returned: `null` when there is no row, the row otherwise.
     *
     * @return array<string, mixed>|null
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public static function row(#[SensitiveParameter] mixed $fetched): ?array
    {
        if ($fetched === false) {
            return null;
        }

        if (!is_array($fetched)) {
            throw new VerificationInternalException('The database returned a row of an unexpected shape.');
        }

        $row = [];

        foreach ($fetched as $name => $value) {
            if (!is_string($name)) {
                throw new VerificationInternalException('The database returned a row of an unexpected shape.');
            }

            $row[$name] = $value;
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    public static function int(#[SensitiveParameter] array $row, string $name): int
    {
        return self::exactInt(self::value($row, $name)) ?? throw self::fault($name);
    }

    /**
     * A non-negative integer the database returned, as an `int`, or `null` when it is not one or does not fit.
     *
     * Every integer column of the schema is unsigned, so a negative value is refused whether the driver returns it
     * as an `int` or as a string; `0` and `PHP_INT_MAX` are kept. Drivers may return integers as strings. A cast would turn an unsigned value above `PHP_INT_MAX` into
     * `PHP_INT_MAX` itself, so one stored id would stand for another; only a string that converts back to itself
     * is accepted.
     */
    public static function exactInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/\A(?:0|[1-9]\d{0,18})\z/', $value) === 1 && (string) (int) $value === $value) {
            return (int) $value;
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    public static function nullableInt(#[SensitiveParameter] array $row, string $name): ?int
    {
        return self::value($row, $name) === null ? null : self::int($row, $name);
    }

    /** @param array<string, mixed> $row */
    public static function string(#[SensitiveParameter] array $row, string $name): string
    {
        $value = self::value($row, $name);

        return is_string($value) ? $value : throw self::fault($name);
    }

    /** @param array<string, mixed> $row */
    public static function nullableString(#[SensitiveParameter] array $row, string $name): ?string
    {
        return self::value($row, $name) === null ? null : self::string($row, $name);
    }

    /**
     * A stored backing value as its enum case. A value no case has is a storage fault like any other: the schema's
     * CHECK constraints refuse it, so it can only come from an altered schema.
     *
     * @template T of BackedEnum
     *
     * @param array<string, mixed> $row
     * @param class-string<T> $enum
     *
     * @return T
     *
     * @throws VerificationInternalException When the column is missing or no case has the stored value.
     */
    public static function enum(#[SensitiveParameter] array $row, string $name, string $enum): BackedEnum
    {
        return $enum::tryFrom(self::string($row, $name)) ?? throw self::fault($name);
    }

    /** @param array<string, mixed> $row */
    public static function time(#[SensitiveParameter] array $row, string $name): DateTimeImmutable
    {
        return Timestamp::fromStorage(self::string($row, $name));
    }

    /** @param array<string, mixed> $row */
    public static function nullableTime(#[SensitiveParameter] array $row, string $name): ?DateTimeImmutable
    {
        return self::value($row, $name) === null ? null : self::time($row, $name);
    }

    /** @param array<string, mixed> $row */
    private static function value(#[SensitiveParameter] array $row, string $name): mixed
    {
        return array_key_exists($name, $row) ? $row[$name] : throw self::fault($name);
    }

    private static function fault(string $name): VerificationInternalException
    {
        return new VerificationInternalException('Stored column `' . $name . '` is missing or has an unexpected shape.');
    }
}
