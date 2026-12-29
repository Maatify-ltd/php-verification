<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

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

    /** The instant as the text a `DATETIME(6)` column stores, converted to UTC. */
    public static function toStorage(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    /**
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public static function fromStorage(string $value): DateTimeImmutable
    {
        $instant = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, new DateTimeZone('UTC'));

        if ($instant === false || $instant->format(self::FORMAT) !== $value) {
            throw new VerificationInternalException('A stored timestamp is not in the documented UTC format.');
        }

        return $instant;
    }

    /**
     * The start of the window of `$seconds` seconds that ends at `$instant`, or `null` when that start lies before the
     * earliest storable instant: the window then covers everything that could ever have been recorded.
     *
     * A counting window has no ceiling, so `$seconds` may exceed the date range; plain date arithmetic would then wrap
     * past the end of the range and land in the future, turning "everything recorded is inside the window" into
     * "nothing is". The answer is exact otherwise, microseconds included, and `null` (no lower bound at all) is the
     * exact answer beyond the range: a clamped date would wrongly exclude a record stored at the earliest instant
     * itself when the comparison is strict.
     */
    public static function windowStart(DateTimeImmutable $instant, int $seconds): ?DateTimeImmutable
    {
        if ($seconds > $instant->getTimestamp() - self::EARLIEST) {
            return null;
        }

        return self::shifted($instant, -$seconds);
    }

    /**
     * `$instant` minus `$seconds`, never earlier than the earliest storable instant: for a cutoff that is compared
     * strictly (`<`), where nothing stored is older than the clamp and the result is therefore exact.
     */
    public static function before(DateTimeImmutable $instant, int $seconds): DateTimeImmutable
    {
        return self::windowStart($instant, $seconds) ?? (new DateTimeImmutable('@' . self::EARLIEST))->setTimezone($instant->getTimezone());
    }

    /**
     * `$instant` plus `$seconds`, never later than the latest storable instant; see {@see self::windowStart()}.
     * Exact up to the bound, microseconds included; beyond it, the greatest storable instant.
     */
    public static function after(DateTimeImmutable $instant, int $seconds): DateTimeImmutable
    {
        if ($seconds > self::LATEST - $instant->getTimestamp()) {
            return (new DateTimeImmutable('@' . self::LATEST))->modify('+999999 microseconds')->setTimezone($instant->getTimezone());
        }

        return self::shifted($instant, $seconds);
    }

    /**
     * `$instant` moved by `$seconds` seconds of elapsed time (negative moves back), in `$instant`'s own timezone.
     *
     * Every duration of the library (a lifetime, a reservation, a counting window, a wait, a retention) is elapsed
     * time, so the arithmetic is done in UTC: relative arithmetic in a zone with a clock change counts wall-clock
     * time instead, and the same instant would then give a different answer in another zone. Exact, microseconds
     * included, and unclamped; {@see self::after()} and {@see self::windowStart()} add the storage bounds.
     */
    public static function shifted(DateTimeImmutable $instant, int $seconds): DateTimeImmutable
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->modify(sprintf('%+d seconds', $seconds))->setTimezone($instant->getTimezone());
    }
}
