<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use Maatify\Verification\Exception\VerificationInternalException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The storage representation of an instant: UTC, microsecond precision, as written to `DATETIME(6)`.
 *
 * @internal
 */
final class Timestamp
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    /** 1000-01-01 00:00:00 UTC, the earliest instant a `DATETIME(6)` column stores: nothing recorded can be older. */
    private const int EARLIEST = -30610224000;

    /** 9999-12-31 23:59:59 UTC, the latest whole second a `DATETIME(6)` column stores. */
    private const int LATEST = 253402300799;

    private function __construct() {}

    public static function toStorage(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    public static function fromStorage(string $value): DateTimeImmutable
    {
        $instant = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, new DateTimeZone('UTC'));

        if ($instant === false || $instant->format(self::FORMAT) !== $value) {
            throw new VerificationInternalException('A stored timestamp is not in the documented UTC format.');
        }

        return $instant;
    }

    /**
     * `$instant` minus `$seconds`, never earlier than the earliest storable instant.
     *
     * A counting window has no ceiling (design 3.2), so `$seconds` may exceed the date range; plain date
     * arithmetic would then wrap past the end of the range and land in the future, turning "everything recorded is
     * inside the window" into "nothing is". Clamping is exact, because no stored instant is older than the bound.
     */
    public static function before(DateTimeImmutable $instant, int $seconds): DateTimeImmutable
    {
        if ($seconds >= $instant->getTimestamp() - self::EARLIEST) {
            return (new DateTimeImmutable('@' . self::EARLIEST))->setTimezone($instant->getTimezone());
        }

        return $instant->modify('-' . $seconds . ' seconds');
    }

    /** `$instant` plus `$seconds`, never later than the latest storable instant; see {@see self::before()}. */
    public static function after(DateTimeImmutable $instant, int $seconds): DateTimeImmutable
    {
        if ($seconds >= self::LATEST - $instant->getTimestamp()) {
            return (new DateTimeImmutable('@' . self::LATEST))->setTimezone($instant->getTimezone());
        }

        return $instant->modify('+' . $seconds . ' seconds');
    }
}
