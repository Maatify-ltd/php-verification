<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\Raised;
use Maatify\Verification\Tests\Support\Redis\Endpoint;
use Maatify\Verification\Tests\Support\Redis\FlakyClient;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\Inspector;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\Tests\Support\Redis\RespScriptClient;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The shipped Redis layer on a real Redis, without the engine (design 3.2 ب-هـ, plan 4أ items 4-7, 9, 11): the
 * lifetime invariant and the throttle index lifetime (E3), the erasure under a declared history, the hazards of a
 * rolled-back server, an outage and its recovery, and memory pressure. Everything that flushes or reconfigures
 * runs on the disposable instance the orchestration started.
 */
final class RedisLayerBehaviorTest extends TestCase
{
    private RespClient $redis;
    private string $prefix;
    private ActorKey $actor;

    protected function setUp(): void
    {
        $this->redis = Endpoint::resp();
        $this->redis->flushAll();
        $this->prefix = 'it:' . bin2hex(random_bytes(6)) . ':';
        $this->actor = new ActorKey(new ActorType('customer'), '42');
    }

    protected function tearDown(): void
    {
        $this->redis->command('CONFIG', 'SET', 'maxmemory', '0');
        $this->redis->command('CONFIG', 'SET', 'maxmemory-policy', 'noeviction');
        $this->redis->flushAll();
    }

    private function email(): VerificationPurpose
    {
        return new VerificationPurpose('email_verification');
    }

    private function reset(): VerificationPurpose
    {
        return new VerificationPurpose('password_reset');
    }

    /** @return list<string> */
    private function keys(string $prefix = ''): array
    {
        $keys = $this->redis->command('KEYS', ($prefix === '' ? $this->prefix : $prefix) . '*');

        return is_array($keys) ? array_values(array_map(static fn(mixed $key): string => is_string($key) ? $key : '', $keys)) : [];
    }

    private function consume(RedisIssuanceThrottle $throttle, VerificationPurpose $purpose): ?int
    {
        try {
            $throttle->assertAllowed($this->actor->type, $this->actor->id, $purpose);

            return null;
        } catch (VerificationRateLimitedException $exception) {
            return $exception->retryAfterSeconds;
        }
    }

    /** Two purposes with very different windows: email 60 s, reset the default 86400 s. */
    private function twoWindows(): VerificationPolicyRegistry
    {
        return new VerificationPolicyRegistry([Policies::email(limits: [60 => 5]), Policies::reset()]);
    }

    // ----- E3 and the lifetime invariant (3.2 هـ) -------------------------------------------------------

    /** The target witness of E3: a short-window purpose after a long-window one must not shorten the index. */
    public function testTheThrottleIndexNeverExpiresBeforeAKeyItPointsTo(): void
    {
        $throttle = Fixtures::throttle($this->redis, $this->prefix, $this->twoWindows());

        self::assertNull($this->consume($throttle, $this->reset()), 'the long window first');
        self::assertNull($this->consume($throttle, $this->email()), 'then the short window');

        $canonical = $this->actor->canonical();
        $index = $this->redis->command('PTTL', $this->prefix . 'ti:' . $canonical);
        $long = $this->redis->command('PTTL', $this->prefix . 't:' . $canonical . ':password_reset');

        self::assertIsInt($index);
        self::assertIsInt($long);
        self::assertGreaterThanOrEqual($long - 2000, $index, 'The index must live at least as long as the longest key it points to.');
        self::assertGreaterThan(80_000_000, $index, 'The short-window call did not pull the index down to its own 60 s.');
    }

    public function testEveryKeyOfAFullScenarioHasALifetimeWithinItsBound(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $throttle = Fixtures::throttle($this->redis, $this->prefix, $this->twoWindows());
        $view = new FlowViewDTO([], false, null);

        foreach ([$this->email(), $this->reset()] as $purpose) {
            $cache->put($cache->beginRead($this->actor), $purpose, $view, 3600);
            self::assertNull($this->consume($throttle, $purpose));
        }

        $bounds = ['g:' => 86_400_000, 'p:' => 86_400_000, 'e:' => 3_600_000, 'ti:' => 86_400_000];
        $seen = [];

        foreach ($this->keys() as $key) {
            $segment = substr($key, strlen($this->prefix));
            $ttl = $this->redis->command('PTTL', $key);
            self::assertIsInt($ttl);
            self::assertGreaterThan(0, $ttl, $segment . ' has no lifetime: every key the adapters write must expire.');

            $bound = str_starts_with($segment, 't:') ? (str_ends_with($segment, ':email_verification') ? 60_000 : 86_400_000) : $bounds[substr($segment, 0, str_starts_with($segment, 'ti:') ? 3 : 2)] ?? 0;
            self::assertLessThanOrEqual($bound, $ttl, $segment . ' outlives its bound.');
            $seen[substr($segment, 0, str_starts_with($segment, 'ti:') ? 3 : 2)] = true;
        }

        self::assertSame(['e:', 'g:', 'p:', 't:', 'ti:'], array_keys(array_merge(array_fill_keys(['e:', 'g:', 'p:', 't:', 'ti:'], true), $seen)), 'All five key kinds were exercised.');
        self::assertCount(5, $seen);
    }

    // ----- erasure under a declared history (3.2 هـ) ----------------------------------------------------

    /** Keys as an older version would have left them: a retired prefix with a purpose the registry no longer lists. */
    private function legacyKeys(string $old, int $ttlSeconds = 3000): void
    {
        $canonical = $this->actor->canonical();
        $this->redis->command('SET', $old . 'e:' . $canonical . ':legacy_purpose', Inspector::payload('g', new FlowViewDTO([], false, null)), 'EX', $ttlSeconds);
        $this->redis->command('SET', $old . 'g:' . $canonical, 'g', 'EX', 80_000);
        $this->redis->command('ZADD', $old . 't:' . $canonical . ':legacy_purpose', 1, 'x');
        $this->redis->command('PEXPIRE', $old . 't:' . $canonical . ':legacy_purpose', 3_000_000);
    }

    public function testACompleteDeclaredHistoryErasesEverythingIncludingRetiredPrefixesAndDroppedPurposes(): void
    {
        $old = 'old:' . bin2hex(random_bytes(4)) . ':';
        $this->legacyKeys($old);
        $history = ['complete' => true, 'retired' => [['prefix' => $old, 'purposes' => ['legacy_purpose'], 'maxTtlSeconds' => 86400]]];
        $cache = Fixtures::cache($this->redis, $this->prefix, $history);
        $throttle = Fixtures::throttle($this->redis, $this->prefix, null, $history);
        $cache->put($cache->beginRead($this->actor), $this->email(), new FlowViewDTO([], false, null), 60);
        $this->consume($throttle, $this->email());

        $cache->invalidateActor($this->actor);
        $throttle->eraseActor($this->actor->type, $this->actor->id);

        self::assertSame([], $this->keys($old), 'The declared retired prefix and its dropped purpose are cleared.');
        self::assertSame([], $this->keys(), 'Nothing is left under the current prefix.');
    }

    public function testAnIncompleteHistoryFailsEvenWhenEverythingWasFoundAndDeleted(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix, ['complete' => false, 'retired' => []]);
        $cache->put($cache->beginRead($this->actor), $this->email(), new FlowViewDTO([], false, null), 60);

        self::assertInstanceOf(VerificationInfrastructureException::class, Raised::by(fn() => $cache->invalidateActor($this->actor)), 'An erasure whose history is not attested complete must not report success.');

        self::assertSame([], $this->keys(), 'It still deleted what it could.');
    }

    public function testALiveKeyUnderAnUndeclaredPrefixIsNeverClaimedErasedAndTheNegativeControlShowsWhy(): void
    {
        $undeclared = 'undeclared:' . bin2hex(random_bytes(4)) . ':';
        $this->legacyKeys($undeclared);
        $cache = Fixtures::cache($this->redis, $this->prefix, ['complete' => false, 'retired' => []]);

        self::assertInstanceOf(VerificationInfrastructureException::class, Raised::by(fn() => $cache->invalidateActor($this->actor)), 'An undeclared live key must leave the erasure incomplete, never successful.');

        self::assertNotSame([], $this->keys($undeclared), 'The key the history did not declare is out of the erasure scope, so the call reported failure instead of Erased.');
    }

    public function testADroppedPurposeStillInTheIndexIsFoundWithoutBeingDeclared(): void
    {
        $canonical = $this->actor->canonical();
        $this->redis->command('SET', $this->prefix . 'e:' . $canonical . ':dropped', Inspector::payload('g', new FlowViewDTO([], false, null)), 'EX', 600);
        $this->redis->command('SADD', $this->prefix . 'p:' . $canonical, 'dropped');
        $this->redis->command('EXPIRE', $this->prefix . 'p:' . $canonical, 86400);

        Fixtures::cache($this->redis, $this->prefix)->invalidateActor($this->actor);

        self::assertSame([], $this->keys());
    }

    public function testALostIndexOrLostKeysNeverPreventACompleteErasure(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $throttle = Fixtures::throttle($this->redis, $this->prefix);

        foreach ([$this->email(), $this->reset()] as $purpose) {
            $cache->put($cache->beginRead($this->actor), $purpose, new FlowViewDTO([], false, null), 60);
            $this->consume($throttle, $purpose);
        }

        $canonical = $this->actor->canonical();
        $this->redis->command('DEL', $this->prefix . 'p:' . $canonical, $this->prefix . 'ti:' . $canonical, $this->prefix . 'g:' . $canonical);

        $cache->invalidateActor($this->actor);
        $throttle->eraseActor($this->actor->type, $this->actor->id);

        self::assertSame([], $this->keys(), 'The registry purposes are always in scope, whatever the index says.');
    }

    public function testAnInconsistentDeclarationFailsAndStillClears(): void
    {
        $canonical = $this->actor->canonical();
        $cache = Fixtures::cache($this->redis, $this->prefix);

        $this->redis->command('SET', $this->prefix . 'e:' . $canonical . ':email_verification', 'x');
        $this->expectFailure(static fn() => $cache->invalidateActor(new ActorKey(new ActorType('customer'), '42')), 'a key without a lifetime');
        self::assertSame([], $this->keys());

        $old = 'old:' . bin2hex(random_bytes(4)) . ':';
        $this->legacyKeys($old, 3000);
        $understated = Fixtures::cache($this->redis, $this->prefix, ['complete' => true, 'retired' => [['prefix' => $old, 'purposes' => ['legacy_purpose'], 'maxTtlSeconds' => 10]]]);
        $this->expectFailure(static fn() => $understated->invalidateActor(new ActorKey(new ActorType('customer'), '42')), 'a key that outlives the declared bound');
        self::assertSame([], $this->keys($old . 'e:'), 'The cache erasure cleared the cache keys of the retired prefix.');
        self::assertSame([], $this->keys($old . 'g:'));
    }

    /** @param \Closure(): mixed $call */
    private function expectFailure(\Closure $call, string $why): void
    {
        self::assertInstanceOf(VerificationInfrastructureException::class, Raised::by($call), 'Must fail: ' . $why);
    }

    public function testTheErasureNeverReachesAnotherDatabaseOfTheSameServer(): void
    {
        $other = Endpoint::resp();
        $other->command('SELECT', 1);
        $key = $this->prefix . 'g:' . $this->actor->canonical();
        $other->command('SET', $key, 'g', 'EX', 600);

        Fixtures::cache($this->redis, $this->prefix)->invalidateActor($this->actor);

        self::assertSame('g', $other->command('GET', $key), 'One EVAL cannot cross databases: the operator must establish completion there separately.');
        $other->command('DEL', $key);
    }

    // ----- corrupt data is a failure, a valid entry of another generation is an ordinary miss -------------

    /** @return iterable<string, array{string}> */
    public static function corruptStoredEntries(): iterable
    {
        yield 'not json' => ['{{{'];
        yield 'no generation' => ['{"l":[],"x":false,"n":null}'];
        yield 'a numeric generation' => ['{"g":7,"l":[],"x":false,"n":null}'];
        yield 'a wrong-typed exhausted flag' => ['{"g":"CURRENT","l":[],"x":"yes","n":null}'];
        yield 'an invalid date' => ['{"g":"CURRENT","l":[[1,"2026-02-31T00:00:00.000000",1]],"x":false,"n":null}'];
        yield 'flows that are not a list' => ['{"g":"CURRENT","l":{"a":1},"x":false,"n":null}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corruptStoredEntries')]
    public function testACorruptStoredEntryIsAnInfrastructureFailureOnARealServer(string $payload): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $token = $cache->beginRead($this->actor);
        $this->redis->command('SET', $this->prefix . 'e:' . $this->actor->canonical() . ':email_verification', str_replace('CURRENT', $token->generation, $payload), 'EX', 60);

        $this->expectFailure(fn() => $cache->get($this->actor, $this->email()), 'a corrupt entry must never be served or taken for a miss');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corruptStoredEntries')]
    public function testACorruptEntryOfAnotherGenerationIsStillAFailureNotAMiss(string $payload): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $cache->beginRead($this->actor);
        // The generation is a different, live one: only a well-formed entry may be a miss for that reason.
        $this->redis->command('SET', $this->prefix . 'e:' . $this->actor->canonical() . ':email_verification', str_replace('CURRENT', 'a-different-generation', $payload), 'EX', 60);

        $this->expectFailure(fn() => $cache->get($this->actor, $this->email()), 'a corrupt entry is a failure whatever generation it carries');
    }

    public function testTheExactReportedCaseIsAFailure(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $cache->beginRead($this->actor);
        $this->redis->command('SET', $this->prefix . 'e:' . $this->actor->canonical() . ':email_verification', '{"g":"old","l":[],"x":"invalid","n":null}', 'EX', 60);

        $this->expectFailure(fn() => $cache->get($this->actor, $this->email()), 'a stale-generation entry with a wrong-typed flag is corrupt, not a miss');
    }

    public function testAValidEntryOfAnotherGenerationIsAnOrdinaryMiss(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $token = $cache->beginRead($this->actor);
        $this->redis->command('SET', $this->prefix . 'e:' . $this->actor->canonical() . ':email_verification', Inspector::payload('another-generation', new FlowViewDTO([], false, null)), 'EX', 60);

        self::assertNull($cache->get($this->actor, $this->email()), 'A well-formed entry of a stale generation is just a miss.');
        self::assertNotSame('another-generation', $token->generation);
    }

    // ----- rollback of the server's history (3.2 د) -----------------------------------------------------

    public function testARolledBackServerCanServeAStaleEntryAndOnlyRotatingThePrefixOrNoCacheClosesIt(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $view = new FlowViewDTO([], false, null);
        $token = $cache->beginRead($this->actor);
        $cache->put($token, $this->email(), $view, 60);
        $saved = [];

        foreach ($this->keys() as $key) {
            $saved[$key] = [$this->redis->command('DUMP', $key), $this->redis->command('PTTL', $key)];
        }

        $cache->invalidateActor($this->actor);
        self::assertNull($cache->get($this->actor, $this->email()), 'Before the rollback the invalidation is effective.');

        // The server's state goes back to before the invalidation (a restored snapshot, a failover to a lagging copy).
        foreach ($saved as $key => [$dump, $ttl]) {
            self::assertIsString($dump);
            self::assertIsInt($ttl);
            $this->redis->command('RESTORE', $key, $ttl, $dump);
        }

        self::assertInstanceOf(FlowViewDTO::class, $cache->get($this->actor, $this->email()), 'The hazard is real and is not claimed away: the old entry is served again within its TTL.');
        self::assertTrue($cache->put($token, $this->email(), $view, 60), 'And a token taken before the invalidation is accepted again.');

        $rotated = Fixtures::cache($this->redis, 'rotated:' . $this->prefix);
        self::assertNull($rotated->get($this->actor, $this->email()), 'Rotating the prefix makes everything of the rolled-back state unreadable at once.');
    }

    public function testFlushingTheIsolatedCacheInstanceClosesTheRollbackHazardToo(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $cache->put($cache->beginRead($this->actor), $this->email(), new FlowViewDTO([], false, null), 60);

        $this->redis->flushAll();

        self::assertNull($cache->get($this->actor, $this->email()));
        self::assertNotSame('', $cache->beginRead($this->actor)->generation, 'A fresh generation is issued and the cache refills from the database.');
    }

    // ----- outage and recovery (4أ 4 and 7) -------------------------------------------------------------

    public function testAnOutageFailsEachOperationOnceNeverReplaysItAndTheLayerWorksAgainAtOnce(): void
    {
        $client = new FlakyClient(new RespScriptClient($this->redis));
        $cache = Fixtures::cache($client, $this->prefix);
        $throttle = Fixtures::throttle($client, $this->prefix, $this->twoWindows());

        $client->down = true;
        $before = $client->attempts;
        $this->expectFailure(fn() => $cache->beginRead($this->actor), 'cache during the outage');
        $this->expectFailure(fn() => $throttle->assertAllowed($this->actor->type, $this->actor->id, $this->email()), 'throttle during the outage (fail closed)');
        self::assertSame(2, $client->attempts - $before, 'One attempt per operation: nothing is replayed.');
        self::assertSame([], $this->keys(), 'Nothing reached the server.');

        $client->down = false;
        $token = $cache->beginRead($this->actor);
        self::assertTrue($cache->put($token, $this->email(), new FlowViewDTO([], false, null), 60));
        self::assertNull($this->consume($throttle, $this->email()), 'The throttle answers again as soon as the client does.');
    }

    public function testAnEntryStaysServedAfterAFailedInvalidationUntilItsLifetimeEnds(): void
    {
        $client = new FlakyClient(new RespScriptClient($this->redis));
        $cache = Fixtures::cache($client, $this->prefix);
        $cache->put($cache->beginRead($this->actor), $this->email(), new FlowViewDTO([], false, null), 3);

        $client->down = true;
        $this->expectFailure(fn() => $cache->invalidateActor($this->actor), 'the invalidation during the outage');
        $client->down = false;

        self::assertInstanceOf(FlowViewDTO::class, $cache->get($this->actor, $this->email()), 'After Redis returns, the old entry is served for the rest of its lifetime (documented; Fresh and every decision are unaffected).');
        // Lifetime 3 seconds: a wide margin to still be served above, and 4 seconds is a full second past the end.
        sleep(4);
        self::assertNull($cache->get($this->actor, $this->email()), 'And it ends by its own lifetime.');
    }

    public function testFlushingForgetsThrottleCountsAndAFreshCacheGenerationIsIssued(): void
    {
        $throttle = Fixtures::throttle($this->redis, $this->prefix, new VerificationPolicyRegistry([Policies::email(limits: [3600 => 1]), Policies::reset()]));
        self::assertNull($this->consume($throttle, $this->email()));
        self::assertNotNull($this->consume($throttle, $this->email()));

        $this->redis->flushAll();

        self::assertNull($this->consume($throttle, $this->email()), 'The counts are volatile (documented): the limit is weaker here, nowhere stricter.');
    }

    // ----- memory pressure (4أ 11) ----------------------------------------------------------------------

    private function usedMemory(): int
    {
        $info = $this->redis->command('INFO', 'memory');
        self::assertIsString($info);

        if (preg_match('/used_memory:(\d+)/', $info, $match) !== 1) {
            throw new \RuntimeException('INFO memory has no used_memory.');
        }

        return (int) $match[1];
    }

    /**
     * Writes filler until the server refuses one, and says whether it did. Only the server's own OOM refusal ends the
     * loop: any other failure is a real fault and propagates. Under `allkeys-lru` the server evicts instead of
     * refusing, so the loop then runs to its end and returns false.
     */
    private function fillUntilFull(): bool
    {
        $this->redis->command('CONFIG', 'SET', 'maxmemory', (string) ($this->usedMemory() + 400_000));
        $payload = str_repeat('x', 5000);

        for ($i = 0; $i < 300; ++$i) {
            try {
                $this->redis->command('SET', 'filler:' . $i, $payload);
            } catch (Throwable $refusal) {
                if (!str_contains($refusal->getMessage() . ($refusal->getPrevious()?->getMessage() ?? ''), 'OOM')) {
                    throw $refusal;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * A `noeviction` server that is over its limit by a wide, stable margin. `used_memory` moves by buffers and
     * allocator state while a test runs (more under load), so a limit set a few hundred bytes under it is not a full
     * server for long; a limit of half of what is used stays below it whatever the jitter.
     */
    private function makeServerFull(): void
    {
        $this->redis->command('CONFIG', 'SET', 'maxmemory-policy', 'noeviction');
        self::assertTrue($this->fillUntilFull(), 'The filler must reach the memory limit.');
        $this->redis->command('CONFIG', 'SET', 'maxmemory', (string) intdiv($this->usedMemory(), 2));
    }

    public function testTheFullStateSurvivesMemoryBeingFreedWhileTheTestRuns(): void
    {
        $this->makeServerFull();

        // What a busy host does to used_memory between the setup and the write: free tens of kilobytes.
        for ($i = 0; $i < 20; ++$i) {
            $this->redis->command('DEL', 'filler:' . $i);
        }

        $refused = Raised::by(fn() => $this->redis->command('SET', 'one-more', 'x'));
        self::assertNotNull($refused, 'A write on a full server stays refused after memory is freed.');
    }

    public function testUnderEvictionTheCacheTakesTheMissAndNeverServesAnOrphan(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $view = new FlowViewDTO([], false, null);
        $cache->put($cache->beginRead($this->actor), $this->email(), $view, 600);

        $this->redis->command('CONFIG', 'SET', 'maxmemory-policy', 'allkeys-lru');
        $this->fillUntilFull();
        // Whatever was evicted, an entry is served only while its generation key exists and matches.
        $this->redis->command('DEL', $this->prefix . 'g:' . $this->actor->canonical());

        self::assertNull($cache->get($this->actor, $this->email()), 'A lost generation turns the surviving entry into a miss, never a stale hit.');
        self::assertNotSame('', $cache->beginRead($this->actor)->generation);
    }

    /**
     * Measured on Redis 7.4: above `maxmemory` with `noeviction`, a plain write is refused, and whether a script that
     * has not yet written is refused depends on the server's state when the EVAL starts. The adapter's contract does
     * not depend on that: every call either fails (an infrastructure failure, nothing recorded) or succeeds with its
     * count recorded. Both outcomes are asserted against what is actually stored.
     */
    public function testOnAFullServerAPlainWriteIsRefusedAndEveryThrottleCallEitherFailsWithNothingRecordedOrIsRecorded(): void
    {
        $throttle = Fixtures::throttle($this->redis, $this->prefix, new VerificationPolicyRegistry([Policies::email(limits: [3600 => 50]), Policies::reset()]));
        $this->makeServerFull();

        $refused = Raised::by(fn() => $this->redis->command('SET', 'one-more', 'x'));
        self::assertNotNull($refused, 'A plain write on a full server must be refused.');
        self::assertStringContainsString('OOM', $refused->getMessage());

        $key = $this->prefix . 't:' . $this->actor->canonical() . ':email_verification';
        $failed = 0;
        $recorded = 0;

        for ($call = 0; $call < 6; ++$call) {
            $before = $this->redis->command('ZCARD', $key);
            $outcome = Raised::by(fn() => $this->consume($throttle, $this->email()));
            $after = $this->redis->command('ZCARD', $key);

            if ($outcome === null) {
                ++$recorded;
                self::assertSame(is_int($before) ? $before + 1 : -1, $after, 'A call that succeeded recorded its count.');
            } else {
                ++$failed;
                self::assertInstanceOf(VerificationInfrastructureException::class, $outcome, 'A refused script is a closed failure.');
                self::assertSame($before, $after, 'A call that failed recorded nothing.');
            }
        }

        self::assertSame(6, $failed + $recorded);
    }

    /**
     * The deterministic cases, with a server that refuses every write (`maxmemory` of one byte, `noeviction`).
     * Measured on 7.4: a script is refused for memory only at its first write command, and a command flagged as a
     * write (even `ZREMRANGEBYSCORE` on a missing key) counts as that first write. So a script that opens with a
     * plain `SET` (the cache store) gets the server's OOM error, and one that opens with a sorted-set trim (the
     * throttle) is allowed to finish. Both are asserted against what is stored: no success without a record, no
     * record behind a failure.
     */
    public function testWhenTheServerRefusesAScriptsFirstWriteTheCacheStoreFailsClosedAndNothingIsStored(): void
    {
        $cache = Fixtures::cache($this->redis, $this->prefix);
        $token = $cache->beginRead($this->actor);
        $entry = $this->prefix . 'e:' . $this->actor->canonical() . ':email_verification';
        $this->redis->command('CONFIG', 'SET', 'maxmemory-policy', 'noeviction');
        $this->redis->command('CONFIG', 'SET', 'maxmemory', '1');

        $outcome = Raised::by(fn() => $cache->put($token, $this->email(), new FlowViewDTO([], false, null), 60));

        $this->redis->command('CONFIG', 'SET', 'maxmemory', '0');
        self::assertInstanceOf(VerificationInfrastructureException::class, $outcome, 'A store the server refuses for memory is a failure, never a refusal or a success.');
        $previous = $outcome->getPrevious();
        self::assertNotNull($previous);
        self::assertStringContainsString('OOM', $previous->getMessage(), 'It is the server\'s own OOM reply.');
        self::assertSame(0, $this->redis->command('EXISTS', $entry), 'Nothing was stored.');
        self::assertSame(0, $this->redis->command('EXISTS', $this->prefix . 'p:' . $this->actor->canonical()), 'No index was created for it.');
        self::assertTrue($cache->put($token, $this->email(), new FlowViewDTO([], false, null), 60), 'With memory back the same store succeeds.');
    }

    public function testEveryClientRaisesTheServersOomReplyForAScriptWhoseFirstWriteIsRefused(): void
    {
        $this->redis->command('CONFIG', 'SET', 'maxmemory-policy', 'noeviction');
        $this->redis->command('CONFIG', 'SET', 'maxmemory', '1');

        try {
            foreach (Endpoint::clients() as $name => $client) {
                $outcome = Raised::by(static fn() => $client->eval('return redis.call("SET", KEYS[1], "x")', ['oom-probe'], []));

                self::assertNotNull($outcome, $name . ' must raise the OOM error, not return a value.');
                self::assertStringContainsString('OOM', $outcome->getMessage() . ($outcome->getPrevious()?->getMessage() ?? ''), $name);
            }
        } finally {
            $this->redis->command('CONFIG', 'SET', 'maxmemory', '0');
        }

        self::assertSame(0, $this->redis->command('EXISTS', 'oom-probe'));
    }

    public function testTheThrottleOnARefusingServerIsRecordedSoASuccessAlwaysHasItsCount(): void
    {
        $throttle = Fixtures::throttle($this->redis, $this->prefix, new VerificationPolicyRegistry([Policies::email(limits: [3600 => 2]), Policies::reset()]));
        $key = $this->prefix . 't:' . $this->actor->canonical() . ':email_verification';
        $this->redis->command('CONFIG', 'SET', 'maxmemory-policy', 'noeviction');
        $this->redis->command('CONFIG', 'SET', 'maxmemory', '1');

        $first = $this->consume($throttle, $this->email());
        $second = $this->consume($throttle, $this->email());
        $third = $this->consume($throttle, $this->email());
        $this->redis->command('CONFIG', 'SET', 'maxmemory', '0');

        self::assertNull($first);
        self::assertNull($second);
        self::assertNotNull($third, 'The limit still holds: the allowed calls were counted.');
        self::assertSame(2, $this->redis->command('ZCARD', $key), 'Every success has its count.');
    }

    /** A script error after a write would leave state behind (Lua is isolated, not rolled back): types are checked first. */
    public function testAWrongTypedKeyFailsBeforeAnyWriteSoNothingIsLeftBehind(): void
    {
        $throttle = Fixtures::throttle($this->redis, $this->prefix);
        $index = $this->prefix . 'ti:' . $this->actor->canonical();
        $zset = $this->prefix . 't:' . $this->actor->canonical() . ':email_verification';
        $this->redis->command('SET', $index, 'not a set');

        $this->expectFailure(fn() => $this->consume($throttle, $this->email()), 'the index key holds a string');
        self::assertSame(0, $this->redis->command('EXISTS', $zset), 'The count was not recorded, so no key exists without its index.');
        self::assertSame(-1, $this->redis->command('TTL', $index), 'The foreign key was not touched.');

        $this->redis->command('DEL', $index);
        $this->redis->command('SET', $zset, 'not a zset');
        $this->expectFailure(fn() => $this->consume($throttle, $this->email()), 'the count key holds a string');
        self::assertSame(0, $this->redis->command('EXISTS', $index), 'No index was created for a failed call.');

        $cache = Fixtures::cache($this->redis, $this->prefix);
        $token = $cache->beginRead($this->actor);
        $this->redis->command('SET', $this->prefix . 'p:' . $this->actor->canonical(), 'not a set');
        $this->expectFailure(fn() => $cache->put($token, $this->email(), new FlowViewDTO([], false, null), 60), 'the purposes index holds a string');
        self::assertSame(0, $this->redis->command('EXISTS', $this->prefix . 'e:' . $this->actor->canonical() . ':email_verification'), 'The entry was not stored.');
    }

    public function testTheWidestAcceptedWindowKeepsExactLifetimesAndTheIndexOutlivesIt(): void
    {
        $max = RedisIssuanceThrottle::MAX_WINDOW_SECONDS;
        $registry = new VerificationPolicyRegistry([Policies::email(limits: [$max => 2]), Policies::reset()]);
        $throttle = Fixtures::throttle($this->redis, $this->prefix, $registry);

        self::assertNull($this->consume($throttle, $this->email()));

        $key = $this->prefix . 't:' . $this->actor->canonical() . ':email_verification';
        $index = $this->prefix . 'ti:' . $this->actor->canonical();
        $ttl = $this->redis->command('PTTL', $key);
        $indexTtl = $this->redis->command('PTTL', $index);
        self::assertIsInt($ttl);
        self::assertIsInt($indexTtl);
        self::assertGreaterThan($max * 1000 - 5000, $ttl);
        self::assertLessThanOrEqual($max * 1000, $ttl);
        self::assertGreaterThanOrEqual($ttl - 1000, $indexTtl, 'The index never expires before the key it points to.');

        $this->redis->command('SET', $this->prefix . 'foreign', 'x');
        Fixtures::throttle($this->redis, $this->prefix, $registry, ['complete' => true, 'retired' => [['prefix' => 'old:', 'purposes' => ['email_verification'], 'maxTtlSeconds' => $max]]])->eraseActor($this->actor->type, $this->actor->id);
        self::assertSame(0, $this->redis->command('EXISTS', $key), 'Erasure at the widest bound verifies and deletes.');
    }

    // ----- writers of one throttle namespace must share their issuance policies (F13-R2-02) --------------

    private function registryWithWindow(int $window, int $allowed): VerificationPolicyRegistry
    {
        return new VerificationPolicyRegistry([Policies::email(limits: [$window => $allowed])]);
    }

    /** Two counts 30 minutes old, as if the long-window instance had written them. */
    private function seedLongWindowCounts(): void
    {
        $time = $this->redis->command('TIME');
        self::assertIsArray($time);
        self::assertTrue(is_numeric($time[0] ?? null) && is_numeric($time[1] ?? null));
        $now = (int) $time[0] * 1000 + intdiv((int) $time[1], 1000);
        $key = $this->prefix . 't:' . $this->actor->canonical() . ':email_verification';
        $this->redis->command('ZADD', $key, $now - 1_800_000, 'a', $now - 1_790_000, 'b');
        $this->redis->command('PEXPIRE', $key, 3_600_000);
    }

    public function testWritersWithTheSamePoliciesShareTheirCountsAndTheyAreEnforced(): void
    {
        $this->seedLongWindowCounts();
        $first = Fixtures::throttle($this->redis, $this->prefix, $this->registryWithWindow(3600, 2));
        $second = Fixtures::throttle($this->redis, $this->prefix, $this->registryWithWindow(3600, 2));

        self::assertSame(1800, $this->consume($first, $this->email()), 'the existing counts refuse the call (about half an hour is left)');
        self::assertSame(1800, $this->consume($second, $this->email()), 'a second writer with the same policy sees the same counts');
    }

    public function testAWriterWithAShorterWindowPrunesCountsALongerWindowStillNeeds(): void
    {
        $this->seedLongWindowCounts();
        $long = Fixtures::throttle($this->redis, $this->prefix, $this->registryWithWindow(3600, 2));
        $short = Fixtures::throttle($this->redis, $this->prefix, $this->registryWithWindow(60, 100));

        self::assertNotNull($this->consume($long, $this->email()), 'before: the long window refuses');
        self::assertNull($this->consume($short, $this->email()), 'a short-window writer prunes everything older than its own widest window...');
        self::assertNull($this->consume($long, $this->email()), '...so the long-window writer now allows what it had to refuse: the hazard that the documentation forbids (mixed policies on one namespace are unsupported, even with a complete history declaration).');
    }

    public function testASupportedTransitionRotatesThePrefixAndKeepsTheOldOneErasable(): void
    {
        $this->seedLongWindowCounts();
        $old = $this->prefix;
        $new = $old . 'next:';
        $history = ['complete' => true, 'retired' => [['prefix' => $old, 'purposes' => ['email_verification'], 'maxTtlSeconds' => 3600]]];
        $next = Fixtures::throttle($this->redis, $new, $this->registryWithWindow(60, 100), $history);

        self::assertNull($this->consume($next, $this->email()), 'the new policy starts on a new namespace: the old counts are not carried (a documented loss, never a mixed write)');
        $next->eraseActor($this->actor->type, $this->actor->id);
        self::assertSame(0, $this->redis->command('EXISTS', $old . 't:' . $this->actor->canonical() . ':email_verification'), 'the retired namespace is still reached by erasure through the history declaration');
    }

    // ----- required command permissions (F13-R3-04) ----------------------------------------------------

    public function testAnAclThatDeniesACommandTheScriptsNeedLeavesAKeyWithoutALifetimeSoSuchAnAclIsUnsupported(): void
    {
        $user = 'limited-' . bin2hex(random_bytes(4));
        $this->redis->command('ACL', 'SETUSER', $user, 'on', '>pw', '~*', '&*', '+@all', '-expire');

        try {
            $limited = Endpoint::resp();
            self::assertSame('OK', $limited->command('AUTH', $user, 'pw'));
            $token = Fixtures::cache($this->redis, $this->prefix)->beginRead($this->actor);
            $cache = Fixtures::cache($limited, $this->prefix);
            $failure = Raised::by(fn() => $cache->put($token, $this->email(), new FlowViewDTO([], false, null), 60));

            self::assertInstanceOf(VerificationInfrastructureException::class, $failure, 'the denied command surfaces as a failure, never as a success');
            $index = $this->prefix . 'p:' . $this->actor->canonical();
            self::assertSame(1, $this->redis->command('EXISTS', $index), 'a Lua script is not rolled back: the index written before the denied EXPIRE stays...');
            self::assertSame(-1, $this->redis->command('PTTL', $index), '...without a lifetime. The documented precondition (every command the scripts use is permitted) is what bounds every key; a partial ACL is outside the supported configuration.');
        } finally {
            $this->redis->command('ACL', 'DELUSER', $user);
        }
    }
}
