<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Persistence\Column;
use Maatify\Verification\Persistence\Timestamp;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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

    private static function faults(callable $read): bool
    {
        try {
            $read();
        } catch (RuntimeException) {
            return true;
        }

        return false;
    }
}
