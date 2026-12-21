<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Persistence;

use Maatify\Verification\Exception\VerificationInternalException;
use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Repository\Pdo\Column;
use Maatify\Verification\Repository\Pdo\Timestamp;
use PHPUnit\Framework\TestCase;

final class StorageFormatTest extends TestCase
{
    public function testTimestampsAreWrittenAsUtcWithMicrosecondsAndReadBackAsUtc(): void
    {
        $local = new DateTimeImmutable('2026-05-06 12:00:00.250000', new DateTimeZone('Asia/Riyadh'));

        self::assertSame('2026-05-06 09:00:00.250000', Timestamp::toStorage($local));

        $back = Timestamp::fromStorage('2026-05-06 09:00:00.250000');
        self::assertSame('UTC', $back->getTimezone()->getName());
        self::assertSame($local->getTimestamp(), $back->getTimestamp());
        self::assertSame('250000', $back->format('u'));
    }

    public function testAMalformedStoredTimestampIsAStorageFault(): void
    {
        foreach (['', '2026-05-06', '2026-05-06 09:00:00', 'yesterday', '2026-13-40 00:00:00.000000'] as $value) {
            self::assertTrue(self::faults(static fn() => Timestamp::fromStorage($value)), $value);
        }
    }

    public function testColumnsAreReadByTheirDocumentedShapeAndAnythingElseIsAStorageFault(): void
    {
        $row = ['i' => 7, 's' => 'x', 'n' => null, 'd' => '9', 'big' => '9223372036854775807', 'bad' => 'abc', 't' => '2026-05-06 09:00:00.000000'];

        self::assertSame(7, Column::int($row, 'i'));
        self::assertSame(9, Column::int($row, 'd'), 'MySQL drivers may return integers as strings.');
        self::assertSame(PHP_INT_MAX, Column::int($row, 'big'));
        self::assertTrue(self::faults(static fn() => Column::int(['v' => '9223372036854775808'], 'v')), 'No silent clamp above PHP_INT_MAX.');
        self::assertTrue(self::faults(static fn() => Column::int(['v' => '007'], 'v')));
        self::assertNull(Column::nullableInt($row, 'n'));
        self::assertSame(7, Column::nullableInt($row, 'i'));
        self::assertSame('x', Column::string($row, 's'));
        self::assertNull(Column::nullableString($row, 'n'));
        self::assertNull(Column::nullableTime($row, 'n'));
        self::assertSame('2026', Column::time($row, 't')->format('Y'));

        foreach ([
            static fn() => Column::int($row, 'missing'),
            static fn() => Column::int($row, 'bad'),
            static fn() => Column::int($row, 'n'),
            static fn() => Column::string($row, 'i'),
            static fn() => Column::string($row, 'n'),
            static fn() => Column::time($row, 'bad'),
            static fn() => Column::nullableInt($row, 'bad'),
        ] as $read) {
            self::assertTrue(self::faults($read));
        }
    }

    /**
     * A counting window has no ceiling, so the arithmetic must hold at and beyond the storable date range: the result
     * is clamped to the bound (never wrapped), and stays storable.
     */
    public function testWindowArithmeticClampsAtTheStorableRangeInsteadOfWrapping(): void
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00', new DateTimeZone('UTC'));

        self::assertSame('2026-06-01 09:59:00', Timestamp::before($now, 60)->format('Y-m-d H:i:s'));
        self::assertSame('2026-06-01 10:01:00', Timestamp::after($now, 60)->format('Y-m-d H:i:s'));

        foreach ([PHP_INT_MAX, PHP_INT_MAX - 1, 300_000_000_000] as $seconds) {
            $earlier = Timestamp::before($now, $seconds);
            $later = Timestamp::after($now, $seconds);

            self::assertSame('1000-01-01 00:00:00.000000', Timestamp::toStorage($earlier), 'before ' . $seconds);
            self::assertSame('9999-12-31 23:59:59.999999', Timestamp::toStorage($later), 'after ' . $seconds);
            self::assertLessThan($now, $earlier);
            self::assertGreaterThan($now, $later);
        }
    }

    public function testWindowArithmeticIsExactJustInsideTheBoundAndClampsExactlyAtIt(): void
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00', new DateTimeZone('UTC'));
        $span = $now->getTimestamp() - (new DateTimeImmutable('1000-01-01 00:00:00', new DateTimeZone('UTC')))->getTimestamp();

        self::assertSame('1000-01-01 00:00:01.000000', Timestamp::toStorage(Timestamp::before($now, $span - 1)));
        self::assertSame('1000-01-01 00:00:00.000000', Timestamp::toStorage(Timestamp::before($now, $span)));
        self::assertSame('1000-01-01 00:00:00.000000', Timestamp::toStorage(Timestamp::before($now, $span + 1)));
    }

    /** At the exact bound the result is exact, microseconds included; only beyond it is there no lower bound. */
    public function testWindowArithmeticKeepsMicrosecondsAtTheBoundAndHasNoStartBeyondIt(): void
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00.250000', new DateTimeZone('UTC'));
        $span = $now->getTimestamp() - (new DateTimeImmutable('1000-01-01 00:00:00', new DateTimeZone('UTC')))->getTimestamp();

        $atBound = Timestamp::windowStart($now, $span);
        self::assertNotNull($atBound, 'A start exactly on the earliest second is representable.');
        self::assertSame('1000-01-01 00:00:00.250000', Timestamp::toStorage($atBound));
        self::assertSame('1000-01-01 00:00:00.250000', Timestamp::toStorage(Timestamp::before($now, $span)));
        self::assertNull(Timestamp::windowStart($now, $span + 1), 'Beyond the earliest instant there is no start: everything is inside.');
        self::assertNull(Timestamp::windowStart($now, PHP_INT_MAX));

        $latest = new DateTimeImmutable('9999-12-31 23:59:58.500000', new DateTimeZone('UTC'));
        self::assertSame('9999-12-31 23:59:59.500000', Timestamp::toStorage(Timestamp::after($latest, 1)), 'Exact up to the bound.');
        self::assertSame('9999-12-31 23:59:59.999999', Timestamp::toStorage(Timestamp::after($latest, 2)), 'The greatest storable instant beyond it.');
    }

    public function testWindowStartUsesElapsedSecondsAcrossTheCairoClockChange(): void
    {
        $utc = new DateTimeImmutable('2026-04-23 22:15:00.250000', new DateTimeZone('UTC'));
        $local = $utc->setTimezone(new DateTimeZone('Africa/Cairo'));

        foreach ([$utc, $local] as $now) {
            $start = Timestamp::windowStart($now, 1800);
            self::assertNotNull($start);
            self::assertSame('2026-04-23 21:45:00.250000', Timestamp::toStorage($start), $now->getTimezone()->getName());
        }
    }

    public function testTheClampKeepsTheCallersTimezone(): void
    {
        $riyadh = new DateTimeImmutable('2026-06-01 13:00:00', new DateTimeZone('Asia/Riyadh'));

        self::assertSame('Asia/Riyadh', Timestamp::before($riyadh, PHP_INT_MAX)->getTimezone()->getName());
        self::assertSame('Asia/Riyadh', Timestamp::after($riyadh, PHP_INT_MAX)->getTimezone()->getName());
    }

    private static function faults(callable $read): bool
    {
        try {
            $read();
        } catch (VerificationInternalException) {
            return true;
        }

        return false;
    }
}
