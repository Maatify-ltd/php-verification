<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Cache;

use Closure;
use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\Contract\Conformance\ReadCacheConformance;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite on the shipped in-memory adapter, and on adapters broken one rule at a time: a suite that
 * cannot fail proves nothing, so every rule has a negative control.
 */
final class ReadCacheConformanceTest extends TestCase
{
    public function testTheInMemoryCacheConforms(): void
    {
        $clock = MutableClock::at('2026-06-01 10:00:00');

        self::assertSame(
            [],
            ReadCacheConformance::failures(
                static fn(): VerificationReadCacheInterface => new InMemoryReadCache($clock),
                static function (int $seconds) use ($clock): void {
                    $clock->advance('+' . $seconds . ' seconds');
                },
            ),
        );
    }

    public function testTheInMemoryCacheDoesNotGrowWithExpiredEntriesOrInvalidatedActors(): void
    {
        $clock = MutableClock::at('2026-06-01 10:00:00');
        $cache = new InMemoryReadCache($clock);
        $view = new FlowViewDTO([], false, null);
        $purpose = new VerificationPurpose('email_verification');

        for ($i = 1; $i <= 200; ++$i) {
            $actor = new ActorKey(new ActorType('customer'), (string) $i);
            $cache->put($cache->beginRead($actor), $purpose, $view, 1);
        }

        self::assertSame(200, $cache->entryCount());
        $clock->advance('+5 seconds');
        $actor = new ActorKey(new ActorType('customer'), '1');
        $cache->put($cache->beginRead($actor), $purpose, $view, 60);
        self::assertSame(1, $cache->entryCount(), 'Expired entries are swept by the next put.');

        $old = $cache->beginRead($actor);
        $cache->invalidateActor($actor);
        self::assertSame(0, $cache->entryCount());
        self::assertFalse($cache->put($old, $purpose, $view, 60), 'A forgotten generation never matches a later token.');
        self::assertNotSame($old->generation, $cache->beginRead($actor)->generation);
    }

    public function testReadsThatNeverStoreAnythingDoNotAccumulateGenerations(): void
    {
        $cache = new InMemoryReadCache(MutableClock::at('2026-06-01 10:00:00'));
        $tracked = new \ReflectionProperty($cache, 'generations');

        for ($i = 1; $i <= 5000; ++$i) {
            $cache->beginRead(new ActorKey(new ActorType('customer'), (string) $i));
        }

        $held = $tracked->getValue($cache);
        self::assertIsArray($held);
        self::assertLessThanOrEqual(1025, count($held), 'Memory is bounded by what is live, not by every actor ever read.');
    }

    public function testDroppingAnIdleGenerationNeverLetsAnOlderTokenMatch(): void
    {
        $clock = MutableClock::at('2026-06-01 10:00:00');
        $cache = new InMemoryReadCache($clock);
        $view = new FlowViewDTO([], false, null);
        $purpose = new VerificationPurpose('email_verification');
        $first = new ActorKey(new ActorType('customer'), 'first');
        $old = $cache->beginRead($first);

        for ($i = 1; $i <= 3000; ++$i) {
            $cache->beginRead(new ActorKey(new ActorType('customer'), (string) $i));
        }

        self::assertFalse($cache->put($old, $purpose, $view, 60), 'A token whose generation was forgotten is refused, never accepted.');
        self::assertNotSame($old->generation, $cache->beginRead($first)->generation);
        self::assertTrue($cache->put($cache->beginRead($first), $purpose, $view, 60), 'A fresh read stores normally afterwards.');
    }

    public function testARefusedPutLeavesNoStateBehind(): void
    {
        $cache = new InMemoryReadCache(MutableClock::at('2026-06-01 10:00:00'));
        $tracked = new \ReflectionProperty($cache, 'generations');
        $view = new FlowViewDTO([], false, null);
        $purpose = new VerificationPurpose('email_verification');
        $actor = new ActorKey(new ActorType('customer'), 'a');
        $old = $cache->beginRead($actor);
        $cache->invalidateActor($actor);

        self::assertSame([], $tracked->getValue($cache));
        self::assertFalse($cache->put($old, $purpose, $view, 60));
        self::assertSame([], $tracked->getValue($cache), 'A refused put must not register a generation for the actor.');
        self::assertFalse($cache->put($cache->beginRead($actor), $purpose, $view, 0));
    }

    /** @return iterable<string, array{string, Closure(MutableClock): VerificationReadCacheInterface}> */
    public static function brokenAdapters(): iterable
    {
        yield 'ignores the generation on put' => ['stale token', static fn(MutableClock $c) => new BrokenCache($c, ignoreGeneration: true)];
        yield 'invalidation leaves the generation unchanged' => ['generation did not change', static fn(MutableClock $c) => new BrokenCache($c, frozenGeneration: true)];
        yield 'invalidation keeps the entries' => ['survived the invalidation', static fn(MutableClock $c) => new BrokenCache($c, keepEntries: true)];
        yield 'entries ignore the purpose' => ['another purpose read', static fn(MutableClock $c) => new BrokenCache($c, sharePurposes: true)];
        yield 'keys by id only' => ['read the entry of', static fn(MutableClock $c) => new BrokenCache($c, keyByIdOnly: true)];
        yield 'never expires' => ['outlived its lifetime', static fn(MutableClock $c) => new BrokenCache($c, neverExpire: true)];
        yield 'stores with a non-positive lifetime' => ['lifetime of', static fn(MutableClock $c) => new BrokenCache($c, acceptAnyTtl: true)];
        yield 'returns a different view' => ['differs from the one stored', static fn(MutableClock $c) => new BrokenCache($c, corruptViews: true)];
    }

    /** @param Closure(MutableClock): VerificationReadCacheInterface $build */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenAdapters')]
    public function testEachBrokenAdapterIsFlagged(string $expected, Closure $build): void
    {
        $clock = MutableClock::at('2026-06-01 10:00:00');
        $failures = ReadCacheConformance::failures(
            static fn(): VerificationReadCacheInterface => $build($clock),
            static function (int $seconds) use ($clock): void {
                $clock->advance('+' . $seconds . ' seconds');
            },
        );

        self::assertNotSame([], $failures);
        self::assertStringContainsString($expected, implode("\n", $failures));
    }

    public function testAnAdapterThatThrowsEverywhereIsFlaggedNotCrashed(): void
    {
        $failures = ReadCacheConformance::failures(static fn(): VerificationReadCacheInterface => new class implements VerificationReadCacheInterface {
            public function beginRead(ActorKey $actor): ReadToken
            {
                throw new \RuntimeException('down');
            }

            public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
            {
                throw new \RuntimeException('down');
            }

            public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
            {
                throw new \RuntimeException('down');
            }

            public function invalidateActor(ActorKey $actor): void
            {
                throw new \RuntimeException('down');
            }
        });

        self::assertNotSame([], $failures);
        self::assertStringContainsString('threw', implode("\n", $failures));
    }
}
