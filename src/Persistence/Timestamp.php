<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * The storage representation of an instant: UTC, microsecond precision, as written to `DATETIME(6)`.
 *
 * @internal
 */
final class Timestamp
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    private function __construct() {}

    public static function toStorage(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    public static function fromStorage(string $value): DateTimeImmutable
    {
        $instant = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, new DateTimeZone('UTC'));

        if ($instant === false || $instant->format(self::FORMAT) !== $value) {
            throw new RuntimeException('A stored timestamp is not in the documented UTC format.');
        }

        return $instant;
    }
}
