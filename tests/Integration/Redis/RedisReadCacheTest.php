<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Contract\Conformance\ReadCacheConformance;
use Maatify\Verification\Tests\Support\Pipes;
use Maatify\Verification\Tests\Support\ProcessRunner;
use Maatify\Verification\Tests\Support\Redis\RacyRedisReadCache;
use Maatify\Verification\Adapter\Redis\RedisReadCache;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\Inspector;
use Maatify\Verification\Tests\Support\Redis\RespScriptClient;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;

/**
 * The read cache contract on a real Redis (design D17, gate G6): the shared conformance suite, one-command
 * atomicity, and a race of `put` against `invalidateActor` between real processes, with a non-atomic adapter as the
 * negative control that proves the race is really able to catch a stale entry.
 */
final class RedisReadCacheTest extends TestCase
{
    private RespClient $client;

    protected function setUp(): void
    {
        $this->client = RespClient::fromEnvironment();
        $this->client->flushAll();
    }

    private function prefix(): string
    {
        return 'it:' . bin2hex(random_bytes(6)) . ':';
    }

    public function testTheRedisCacheConformsToTheSharedSuite(): void
    {
        self::assertSame(
            [],
            ReadCacheConformance::failures(
                fn(): VerificationReadCacheInterface => Fixtures::cache(RespClient::fromEnvironment(), $this->prefix()),
                static function (int $seconds): void {
                    sleep($seconds);
                },
            ),
        );
    }

    public function testThePutIsOneRedisCommand(): void
    {
        $client = RespClient::fromEnvironment();
        $cache = Fixtures::cache($client, $this->prefix());
        $actor = new ActorKey(new ActorType('customer'), '42');
        $token = $cache->beginRead($actor);
        $before = $client->commands;

        $cache->put($token, new VerificationPurpose('email_verification'), new \Maatify\Verification\DTO\FlowViewDTO([], false, null), 60);

        self::assertSame(1, $client->commands - $before, 'The compare and the set are one script, so nothing runs between them.');
    }

    public function testAnInvalidationLeavesNothingKeyedByTheActorBehind(): void
    {
        $prefix = $this->prefix();
        $cache = Fixtures::cache($this->client, $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $view = new \Maatify\Verification\DTO\FlowViewDTO([], false, null);
        $cache->put($cache->beginRead($actor), new VerificationPurpose('email_verification'), $view, 60);
        $cache->put($cache->beginRead($actor), new VerificationPurpose('password_reset'), $view, 60);
        self::assertNotSame([], $this->client->command('KEYS', $prefix . '*'));

        $cache->invalidateActor($actor);

        self::assertSame([], $this->client->command('KEYS', $prefix . '*'), 'Erasure treats the cached actor id as personal data.');
    }

    /** F10-R1-02: an entry is served only under the generation that is current right now. */
    public function testAnEntryWhoseGenerationExpiredIsNeverServed(): void
    {
        $prefix = $this->prefix();
        $cache = Fixtures::cache($this->client, $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $purpose = new VerificationPurpose('email_verification');
        $cache->put($cache->beginRead($actor), $purpose, new \Maatify\Verification\DTO\FlowViewDTO([], false, null), 3600);
        self::assertNotNull($cache->get($actor, $purpose));

        $this->client->command('PEXPIRE', $prefix . 'g:' . $actor->canonical(), 1);
        usleep(50_000);

        self::assertNull($cache->get($actor, $purpose), 'The generation is gone, so the entry is orphaned and must not be served.');
        $cache->invalidateActor($actor);
        self::assertSame([], $this->client->command('KEYS', $prefix . '*'));
    }

    public function testAnEntryStoredUnderAnotherGenerationIsNeverServed(): void
    {
        $prefix = $this->prefix();
        $cache = Fixtures::cache($this->client, $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $purpose = new VerificationPurpose('email_verification');
        $cache->beginRead($actor);
        $leftover = Inspector::payload('an-older-generation', new \Maatify\Verification\DTO\FlowViewDTO([], false, null));
        $this->client->command('SET', $prefix . 'e:' . $actor->canonical() . ':' . $purpose->value, $leftover, 'EX', 60);

        self::assertNull($cache->get($actor, $purpose), 'An entry that does not carry the current generation is not served, whatever left it there.');
    }

    public function testANullByteInTheCachedStartTimeIsACorruptEntry(): void
    {
        $prefix = $this->prefix();
        $cache = Fixtures::cache($this->client, $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $purpose = new VerificationPurpose('email_verification');
        $token = $cache->beginRead($actor);
        $payload = json_encode(['g' => $token->generation, 'l' => [], 'x' => false, 'n' => "bad\0time"], JSON_THROW_ON_ERROR);
        $this->client->command('SET', $prefix . 'e:' . $actor->canonical() . ':' . $purpose->value, $payload, 'EX', 60);

        $this->expectException(\Maatify\Verification\Exception\VerificationInfrastructureException::class);
        $cache->get($actor, $purpose);
    }

    /**
     * Writes `$payload` (encoded as JSON unless it is a string already) as the entry of customer 42 / email, under
     * the current generation unless another is given.
     *
     * @param array<mixed>|string $payload
     *
     * @return array{RedisReadCache, ActorKey, VerificationPurpose}
     */
    private function stored(array|string $payload, ?string $generation = null): array
    {
        $prefix = $this->prefix();
        $cache = Fixtures::cache($this->client, $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $purpose = new VerificationPurpose('email_verification');
        $current = $cache->beginRead($actor)->generation;
        $json = is_string($payload) ? $payload : json_encode(['g' => $generation ?? $current] + $payload, JSON_THROW_ON_ERROR);
        $this->client->command('SET', $prefix . 'e:' . $actor->canonical() . ':' . $purpose->value, $json, 'EX', 60);

        return [$cache, $actor, $purpose];
    }

    /** @param array<mixed>|string $payload */
    private function corrupt(array|string $payload, ?string $generation = null): \Maatify\Verification\Exception\VerificationInfrastructureException
    {
        [$cache, $actor, $purpose] = $this->stored($payload, $generation);

        try {
            $cache->get($actor, $purpose);
        } catch (\Maatify\Verification\Exception\VerificationInfrastructureException $exception) {
            self::assertFalse($exception->isRetryable(), 'A corrupt entry is not an outage to retry.');
            self::assertSame('The Redis cache returned a corrupt entry.', $exception->getMessage());

            return $exception;
        }

        self::fail('The entry was served instead of being reported corrupt.');
    }

    public function testANullByteInACachedFlowTimeIsACorruptEntry(): void
    {
        $this->corrupt(['l' => [[1, "2026-06-01T10:00:00.000000\0", 3]], 'x' => false, 'n' => null]);
        $this->corrupt(['l' => [], 'x' => false, 'n' => "2026-06-01T10:00:00.000000\0"]);
    }

    public function testAnEntryThatIsNotJsonKeepsTheParserErrorAsItsCause(): void
    {
        self::assertInstanceOf(\JsonException::class, $this->corrupt('{"g":')->getPrevious());
    }

    public function testAnEmptyObjectIsNotTheEmptyListOfFlows(): void
    {
        $this->corrupt(['l' => new \stdClass(), 'x' => false, 'n' => null]);

        [$cache, $actor, $purpose] = $this->stored(['l' => [], 'x' => false, 'n' => null]);
        self::assertEquals(new \Maatify\Verification\DTO\FlowViewDTO([], false, null), $cache->get($actor, $purpose), 'The empty list is a valid entry.');
    }

    public function testRowsAndListsWrittenAsObjectsWithNumericKeysAreCorrupt(): void
    {
        $this->corrupt(['l' => [(object) ['0' => 1, '1' => '2026-06-01T10:00:00.000000', '2' => 3]], 'x' => false, 'n' => null]);
        $this->corrupt(['l' => (object) ['0' => [1, '2026-06-01T10:00:00.000000', 3]], 'x' => false, 'n' => null]);
        $this->corrupt('["g","l","x","n"]');
    }

    public function testAValidRowIsServedAndAnotherGenerationIsAMissOnlyWhenTheEntryIsValid(): void
    {
        [$cache, $actor, $purpose] = $this->stored(['l' => [[9, '2026-06-01T10:00:00.000000', 2]], 'x' => true, 'n' => null]);
        $view = $cache->get($actor, $purpose);
        self::assertNotNull($view);
        self::assertSame(9, $view->liveFlows[0]->flowId->value);
        self::assertSame(2, $view->liveFlows[0]->flowAttemptsRemaining);
        self::assertTrue($view->exhausted);

        [$cache, $actor, $purpose] = $this->stored(['l' => [[9, '2026-06-01T10:00:00.000000', 2]], 'x' => false, 'n' => null], 'another');
        self::assertNull($cache->get($actor, $purpose), 'A valid entry of another generation is a miss.');
        $this->corrupt(['l' => new \stdClass(), 'x' => false, 'n' => null], 'another');
    }

    public function testAnEntryLifetimeIsBoundedAndTheGenerationAndIndexOutliveIt(): void
    {
        $prefix = $this->prefix();
        $cache = Fixtures::cache($this->client, $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $purpose = new VerificationPurpose('email_verification');
        $view = new \Maatify\Verification\DTO\FlowViewDTO([], false, null);

        self::assertFalse($cache->put($cache->beginRead($actor), $purpose, $view, RedisReadCache::MAX_ENTRY_SECONDS + 1), 'A lifetime beyond what the generation covers is refused.');
        self::assertNull($cache->get($actor, $purpose));
        self::assertSame([], $this->client->command('KEYS', $prefix . 'e:*'), 'Nothing was stored.');

        self::assertTrue($cache->put($cache->beginRead($actor), $purpose, $view, RedisReadCache::MAX_ENTRY_SECONDS));
        $entry = $this->ttlMs($prefix . 'e:' . $actor->canonical() . ':' . $purpose->value);

        self::assertGreaterThan($entry - 5000, $this->ttlMs($prefix . 'g:' . $actor->canonical()), 'The generation outlives the longest entry.');
        self::assertGreaterThan($entry - 5000, $this->ttlMs($prefix . 'p:' . $actor->canonical()), 'So does the index that lets an invalidation find it.');
    }

    private function ttlMs(string $key): int
    {
        $value = $this->client->command('PTTL', $key);

        return is_int($value) ? $value : -1;
    }

    public function testAnUnreachableRedisThrowsAndNeverReturnsAView(): void
    {
        $dead = Fixtures::cache(new RespClient('127.0.0.1', 1, 0.2), $this->prefix());
        $actor = new ActorKey(new ActorType('customer'), '42');
        $threw = 0;

        foreach ([
            static fn() => $dead->beginRead($actor),
            static fn() => $dead->get($actor, new VerificationPurpose('email_verification')),
            static fn() => $dead->invalidateActor($actor),
        ] as $call) {
            try {
                $call();
            } catch (\RuntimeException) {
                ++$threw;
            }
        }

        self::assertSame(3, $threw, 'The engine swallows these; the adapter itself must not pretend.');
    }

    /** Whether any entry of the actor was stored under a generation that is not the current one. */
    private function staleEntries(Inspector $cache, ActorKey $actor, int $purposes): int
    {
        $stale = 0;
        $current = $cache->currentGeneration($actor);

        for ($i = 0; $i < $purposes; ++$i) {
            $entry = $cache->entryGeneration($actor, new VerificationPurpose('purpose_' . $i));

            if ($entry !== null && $entry !== $current) {
                ++$stale;
            }
        }

        return $stale;
    }

    public function testPutRacingInvalidationBetweenRealProcessesNeverLeavesAnEntryUnderAStaleGeneration(): void
    {
        $host = (string) getenv('VERIFICATION_INTEGRATION_REDIS_HOST');
        $port = (int) getenv('VERIFICATION_INTEGRATION_REDIS_PORT');
        $script = dirname(__DIR__) . '/Support/redis-child.php';
        $actor = new ActorKey(new ActorType('customer'), '42');
        $entries = 0;

        for ($round = 1; $round <= 5; ++$round) {
            $prefix = $this->prefix();
            $processes = [];

            foreach (['put', 'invalidate'] as $op) {
                $job = json_encode(['host' => $host, 'port' => $port, 'prefix' => $prefix, 'mode' => 'atomic', 'op' => $op, 'n' => 1500], JSON_THROW_ON_ERROR);
                $pipes = [];
                $process = proc_open([PHP_BINARY, $script, $job], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes];
            }

            foreach ($processes as [$process, $pipes]) {
                Pipes::read($pipes, 1);
                $error = Pipes::read($pipes, 2);
                self::assertSame(0, proc_close($process), 'A child failed: ' . $error);
            }

            self::assertSame(0, $this->staleEntries(new Inspector($this->client, $prefix), $actor, 1500), 'Round ' . $round . ': an entry outlived its generation.');

            for ($i = 0; $i < 1500; ++$i) {
                $entries += (new Inspector($this->client, $prefix))->entryGeneration($actor, new VerificationPurpose('purpose_' . $i)) === null ? 0 : 1;
            }
        }

        self::assertGreaterThan(0, $entries, 'No put ever landed, so the race observed nothing.');
    }

    public function testTheInvariantCatchesANonAtomicAdapterWhenAnInvalidationLandsBetweenItsCheckAndItsSet(): void
    {
        $prefix = $this->prefix();
        $real = Fixtures::cache($this->client, $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $racy = new RacyRedisReadCache(
            RespClient::fromEnvironment(),
            $prefix,
            static function () use ($real, $actor): void {
                $real->invalidateActor($actor);
            },
        );

        $token = $racy->beginRead($actor);
        $stored = $racy->put($token, new VerificationPurpose('purpose_0'), new \Maatify\Verification\DTO\FlowViewDTO([], false, null), 60);

        self::assertTrue($stored, 'The non-atomic adapter accepted a put whose generation had already moved.');
        self::assertSame(1, $this->staleEntries(new Inspector($this->client, $prefix), $actor, 1), 'The invariant sees the stale entry.');

        $atomicPrefix = $this->prefix();
        $atomic = Fixtures::cache($this->client, $atomicPrefix);
        $stale = $atomic->beginRead($actor);
        $atomic->invalidateActor($actor);
        self::assertFalse($atomic->put($stale, new VerificationPurpose('purpose_0'), new \Maatify\Verification\DTO\FlowViewDTO([], false, null), 60));
        self::assertSame(0, $this->staleEntries(new Inspector($this->client, $atomicPrefix), $actor, 1), 'The atomic adapter refuses the same interleaving.');
    }

    public function testAProcessSeesAnotherProcessesEntry(): void
    {
        $prefix = $this->prefix();
        $a = Fixtures::cache(RespClient::fromEnvironment(), $prefix);
        $b = Fixtures::cache(RespClient::fromEnvironment(), $prefix);
        $actor = new ActorKey(new ActorType('customer'), '42');
        $purpose = new VerificationPurpose('email_verification');

        $a->put($a->beginRead($actor), $purpose, new \Maatify\Verification\DTO\FlowViewDTO([], true, null), 60);
        $view = $b->get($actor, $purpose);

        self::assertNotNull($view);
        self::assertTrue($view->exhausted);

        $b->invalidateActor($actor);
        self::assertNull($a->get($actor, $purpose), 'An invalidation by one connection is seen by every other.');
        self::assertSame(0, ProcessRunner::run([PHP_BINARY, '-v'], null, [])['status']);
    }
}
