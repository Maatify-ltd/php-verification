<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Cache;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Fiber;
use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\Tests\Support\SuspendingClock;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;

/**
 * One `InMemoryReadCache` instance, with a deterministic interleaving: a fiber runs a cache call and is suspended at
 * the moment it reads the clock, the test runs other calls on the same instance, then resumes it. A `put` holding a
 * token observed before an invalidation must never store its view, whether the cache stayed empty or a newer view
 * was stored meanwhile, and the newer view must survive.
 */
final class InMemoryReadCacheInterleavingTest extends TestCase
{
    private SuspendingClock $clock;

    private InMemoryReadCache $cache;

    protected function setUp(): void
    {
        $this->clock = SuspendingClock::at('2026-06-01 10:00:00');
        $this->cache = new InMemoryReadCache($this->clock);
    }

    private function actor(string $id = '42'): ActorKey
    {
        return new ActorKey(new ActorType('customer'), $id);
    }

    private function purpose(string $value = 'email_verification'): VerificationPurpose
    {
        return new VerificationPurpose($value);
    }

    private function view(int $attempts): FlowViewDTO
    {
        return new FlowViewDTO([new LiveFlowDTO(new FlowId($attempts), new DateTimeImmutable('2026-06-01 11:00:00', new DateTimeZone('UTC')), $attempts)], false, null);
    }

    /**
     * Starts `$call` in a fiber suspended at its read of the clock, runs `$meanwhile`, then finishes `$call`.
     *
     * @param Closure(): mixed $call
     * @param Closure(): void $meanwhile
     */
    private function interleave(Closure $call, Closure $meanwhile): mixed
    {
        $this->clock->suspendNextRead();
        $fiber = new Fiber($call);
        $fiber->start();
        self::assertTrue($fiber->isSuspended(), 'The call reads the clock, so it is suspended there.');

        $meanwhile();

        $fiber->resume();
        self::assertTrue($fiber->isTerminated());

        return $fiber->getReturn();
    }

    public function testAnOldPutSuspendedAcrossAnInvalidationStoresNothing(): void
    {
        $old = $this->cache->beginRead($this->actor());

        $stored = $this->interleave(
            fn(): bool => $this->cache->put($old, $this->purpose(), $this->view(1), 30),
            fn() => $this->cache->invalidateActor($this->actor()),
        );

        self::assertFalse($stored, 'The token predates the invalidation.');
        self::assertNull($this->cache->get($this->actor(), $this->purpose()), 'The cache stays empty.');
        self::assertSame(0, $this->cache->entryCount());
    }

    public function testAnOldPutSuspendedAcrossAnInvalidationAndANewerPutKeepsTheNewerView(): void
    {
        $other = $this->cache->beginRead($this->actor('7'));
        self::assertTrue($this->cache->put($other, $this->purpose(), $this->view(7), 30));
        $sibling = $this->cache->beginRead($this->actor());
        self::assertTrue($this->cache->put($sibling, $this->purpose('password_reset'), $this->view(5), 30));
        $old = $this->cache->beginRead($this->actor());

        $stored = $this->interleave(
            fn(): bool => $this->cache->put($old, $this->purpose(), $this->view(1), 30),
            function (): void {
                $this->cache->invalidateActor($this->actor());
                $newer = $this->cache->beginRead($this->actor());
                self::assertTrue($this->cache->put($newer, $this->purpose(), $this->view(2), 30));
            },
        );

        self::assertFalse($stored);
        self::assertEquals($this->view(2), $this->cache->get($this->actor(), $this->purpose()), 'The newer view survives.');
        self::assertNull($this->cache->get($this->actor(), $this->purpose('password_reset')), 'The invalidation dropped every purpose of the actor.');
        self::assertEquals($this->view(7), $this->cache->get($this->actor('7'), $this->purpose()), 'Another actor is untouched.');
    }

    public function testAReadOfAnExpiredEntrySuspendedAcrossANewerPutKeepsTheNewerView(): void
    {
        $first = $this->cache->beginRead($this->actor());
        self::assertTrue($this->cache->put($first, $this->purpose(), $this->view(1), 10));
        $this->clock->advance(10);

        $read = $this->interleave(
            fn(): ?FlowViewDTO => $this->cache->get($this->actor(), $this->purpose()),
            function (): void {
                $this->cache->invalidateActor($this->actor());
                $newer = $this->cache->beginRead($this->actor());
                self::assertTrue($this->cache->put($newer, $this->purpose(), $this->view(2), 10));
            },
        );

        self::assertEquals($this->view(2), $read, 'The read answers with what the cache holds once it runs.');
        self::assertEquals($this->view(2), $this->cache->get($this->actor(), $this->purpose()), 'The newer view was not removed as expired.');
    }

    /** The sequential control: the same order of calls, with nothing interleaved inside one. */
    public function testSequentiallyAnOldTokenIsRefusedAndTheNewerViewKept(): void
    {
        $old = $this->cache->beginRead($this->actor());
        $this->cache->invalidateActor($this->actor());
        $newer = $this->cache->beginRead($this->actor());
        self::assertTrue($this->cache->put($newer, $this->purpose(), $this->view(2), 30));

        self::assertFalse($this->cache->put($old, $this->purpose(), $this->view(1), 30));
        self::assertEquals($this->view(2), $this->cache->get($this->actor(), $this->purpose()));
    }
}
