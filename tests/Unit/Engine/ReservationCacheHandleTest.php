<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Engine;

use Maatify\Verification\Service\ReservationCacheHandle;
use Maatify\Verification\Tests\Support\BrokenReadCache;
use Maatify\Verification\Tests\Support\CollectingLogger;
use Maatify\Verification\Tests\Support\ThrowingLogger;
use Maatify\Verification\Tests\Support\DefectiveReadCache;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use PHPUnit\Framework\TestCase;

/** The handle runs after the consumer's commit: nothing the cache does may undo or mask a consumption that is final. */
final class ReservationCacheHandleTest extends TestCase
{
    public function testADefectInTheCacheIsLoggedAsAnErrorAndNeverRaised(): void
    {
        $logger = new CollectingLogger();
        $cache = new DefectiveReadCache();

        (new ReservationCacheHandle($cache, new ActorKey(new ActorType('customer'), '42'), $logger))->invalidate();

        self::assertSame(1, $cache->calls);
        self::assertSame(['error: The read cache could not be dropped after a consumption.'], $logger->lines);
    }

    public function testAnOutageIsLoggedAsAWarningAndNeverRaised(): void
    {
        $logger = new CollectingLogger();

        (new ReservationCacheHandle(new BrokenReadCache(), new ActorKey(new ActorType('customer'), '42'), $logger))->invalidate();

        self::assertSame(['warning: The read cache could not be dropped after a consumption.'], $logger->lines);
    }

    public function testALoggerThatThrowsDoesNotChangeTheConsumption(): void
    {
        $logger = new ThrowingLogger();

        (new ReservationCacheHandle(new DefectiveReadCache(), new ActorKey(new ActorType('customer'), '42'), $logger))->invalidate();
        (new ReservationCacheHandle(new BrokenReadCache(), new ActorKey(new ActorType('customer'), '42'), $logger))->invalidate();

        self::assertSame(2, $logger->calls);
    }
}
