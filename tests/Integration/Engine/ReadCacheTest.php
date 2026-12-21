<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\DTO\VerificationSuccessDTO;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\CountingPdo;
use Maatify\Verification\Tests\Support\BrokenReadCache;
use Maatify\Verification\Tests\Support\HookedReadCache;
use Maatify\Verification\Tests\Support\RecordingCache;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Psr\Log\AbstractLogger;
use Throwable;

/**
 * The optional read cache on the engine and a real MariaDB (design D17): `Cached` reads, the post-commit drops,
 * the generation guard under an interleaved write, and the off/on/broken parity of every decision.
 */
final class ReadCacheTest extends EngineTestCase
{
    /** @var list<array{int, int, int}> What another connection saw at each drop: flows, failures, reservations. */
    private array $seen = [];

    private function cached(HookedReadCache|InMemoryReadCache $cache): CoreVerificationService
    {
        return $this->build(cache: $cache);
    }

    /** @return list<array{int, int, int}> */
    private function drops(): array
    {
        return $this->seen;
    }

    private function remaining(FlowViewDTO $view): int
    {
        return $view->liveFlows[0]->flowAttemptsRemaining ?? -1;
    }

    private function scalar(\PDO $connection, string $sql): int
    {
        $statement = $connection->query($sql);
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    public function testACachedReadIsServedFromTheCacheUntilALibraryWriteDropsIt(): void
    {
        $service = $this->cached(new InMemoryReadCache($this->clock));
        $service->startFlow($this->actor(), $this->email());
        $first = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);
        self::assertSame(3, $this->remaining($first));

        // A change the library did not make, so nothing dropped the entry: the cache still answers.
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . '` SET `flow_attempts` = 1');
        self::assertSame(3, $this->remaining($service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached)), 'The entry is served.');
        self::assertSame(2, $this->remaining($service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh)), 'Fresh reads the database.');
        self::assertSame(2, $this->remaining($service->inspect($this->actor(), $this->email())), 'Fresh is the default.');

        $flow = $service->inspect($this->actor(), $this->email())->liveFlows[0]->flowId;
        $good = $service->materialize($flow);
        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $this->wrong($good->reveal())));

        self::assertSame(1, $this->remaining($service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached)), 'The write dropped the entry.');
    }

    public function testACachedReadWithoutACacheIsTheFreshRead(): void
    {
        $this->service->startFlow($this->actor(), $this->email());

        self::assertEquals(
            $this->service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh),
            $this->service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached),
        );
    }

    public function testAnInvalidationBetweenTheDatabaseReadAndThePutRefusesTheStaleView(): void
    {
        $cache = new HookedReadCache(new InMemoryReadCache($this->clock));
        $service = $this->cached($cache);
        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), '000000'));
        $empty = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh);
        self::assertFalse($empty->isLive());

        // The write commits after the cached read has read the database and before it stores what it read.
        $cache->beforePut = function () use ($service): void {
            $service->startFlow($this->actor(), $this->email());
        };
        $stale = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);
        self::assertFalse($stale->isLive(), 'The read itself saw the state before the write.');
        $cache->beforePut = null;

        $next = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);
        self::assertTrue($next->isLive(), 'The refused put left no stale entry behind.');
    }

    public function testEveryLibraryWriteDropsTheActorAfterItsCommit(): void
    {
        $recording = new HookedReadCache(new InMemoryReadCache($this->clock));
        $service = $this->cached($recording);
        $probe = IntegrationDatabase::connect();
        $this->seen = [];
        $recording->onInvalidate = function (ActorKey $actor) use ($probe): void {
            $this->seen[] = [
                $this->scalar($probe, 'SELECT COUNT(*) FROM `' . Tables::LEDGER . '`'),
                $this->scalar($probe, 'SELECT COALESCE(SUM(`failure_total`), 0) FROM `' . Tables::SCOPES . '`'),
                $this->scalar($probe, "SELECT COUNT(*) FROM `" . Tables::LEDGER . "` WHERE `state` = 'consuming'"),
            ];
        };

        $started = $service->startFlow($this->actor(), $this->email());
        self::assertInstanceOf(StartedDTO::class, $started);
        self::assertSame([[1, 0, 0]], $this->seen, 'startFlow: the flow was visible to another connection at the drop.');

        $issued = $service->materialize($started->flowId);
        self::assertCount(2, $this->seen, 'materialize drops.');

        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())));
        self::assertCount(3, $this->seen);
        self::assertSame(1, ($this->drops()[2] ?? [0, 0, 0])[1], 'verify: the recorded failure was visible at the drop.');

        $reservation = $service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertNotNull($reservation);
        self::assertCount(4, $this->seen);
        self::assertSame(1, ($this->drops()[3] ?? [0, 0, 0])[2], 'A reservation: the consuming state was visible at the drop.');

        self::assertTrue($service->releaseConsumption($reservation));
        self::assertCount(5, $this->seen, 'releaseConsumption drops.');

        self::assertTrue($service->releaseIssuance($issued));
        self::assertCount(6, $this->seen, 'releaseIssuance drops.');
    }

    public function testIssueDropsForEachOfItsCommits(): void
    {
        $recording = new RecordingCache();
        $service = $this->build(cache: $recording);

        $service->issue($this->actor(), $this->email());

        self::assertSame([$this->actor()->canonical(), $this->actor()->canonical()], $recording->dropped, 'start and materialize.');
    }

    public function testACachedReadCannotPublishAFlowThatTheConsumerRollsBack(): void
    {
        $service = $this->cached(new InMemoryReadCache($this->clock));
        $actor = $this->actor();
        $purpose = $this->email();

        $this->pdo->beginTransaction();

        try {
            $started = $service->startFlow($actor, $purpose, IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer);
            self::assertInstanceOf(StartedDTO::class, $started);
            self::assertCount(1, $service->inspect($actor, $purpose, ReadConsistencyEnum::Fresh)->liveFlows);
            $service->inspect($actor, $purpose, ReadConsistencyEnum::Cached);
        } finally {
            $this->pdo->rollBack();
        }

        self::assertSame([], $service->inspect($actor, $purpose, ReadConsistencyEnum::Fresh)->liveFlows);
        self::assertSame([], $service->inspect($actor, $purpose, ReadConsistencyEnum::Cached)->liveFlows);
    }

    /**
     * A read transaction opened before another connection deletes the actor and drops the cache keeps seeing the
     * deleted flow in its snapshot. A cached read inside it must not store that snapshot after the drop: once the
     * read transaction ends, a cached read outside it sees what the database holds, with no manual drop and no
     * waiting for the lifetime. The consumer's transaction stays the consumer's.
     */
    public function testACachedReadInsideAnOldSnapshotCannotRefillTheCacheAfterADeletionAndItsDrop(): void
    {
        $cache = new InMemoryReadCache($this->clock);
        $reader = $this->cached($cache);
        $writer = $this->build(pdo: IntegrationDatabase::connect(), cache: $cache);
        $actor = $this->actor();
        $purpose = $this->email();
        $writer->issue($actor, $purpose);

        $this->pdo->beginTransaction();

        try {
            self::assertCount(1, $reader->inspect($actor, $purpose)->liveFlows, 'The snapshot is taken with the flow in it.');

            $erased = $writer->eraseActor($actor);
            self::assertSame(ErasureStatusEnum::Erased, $erased->database, 'The deletion committed.');
            self::assertSame(ErasureStatusEnum::Erased, $erased->cache, 'The cache was dropped after it.');

            $inside = $reader->inspect($actor, $purpose, ReadConsistencyEnum::Cached);
            self::assertCount(1, $inside->liveFlows, 'Inside its snapshot the reader still sees the flow.');
            self::assertTrue($this->pdo->inTransaction(), 'The library neither ended nor replaced the consumer\'s transaction.');
        } finally {
            $this->pdo->commit();
        }

        self::assertSame([], $reader->inspect($actor, $purpose)->liveFlows);
        self::assertSame([], $reader->inspect($actor, $purpose, ReadConsistencyEnum::Cached)->liveFlows, 'The snapshot was never published.');
    }

    /**
     * A reservation ends before its flow expires (120 s flow, 30 s reservation, 30 s cache lifetime, a cached read
     * at the 20th second). A cached read before, at and after the end of the reservation shows what a fresh read
     * shows while a cache entry from the 20th second would still be alive; the view never exposes the reservation.
     */
    public function testACachedViewNeverOutlivesAReservation(): void
    {
        $policy = new VerificationPolicy(
            actorType: new ActorType('customer'),
            purpose: new VerificationPurpose('email_verification'),
            codeKind: \Maatify\Verification\Enum\CodeKindEnum::Otp,
            codeLength: 6,
            ttlSeconds: 120,
            maxAttempts: 3,
            verificationFailureBudget: 5,
            failureBudgetWindowSeconds: 3600,
            resendCooldownSchedule: [60, 120, 300],
            resendCooldownWindowSeconds: 3600,
            maxReleasesPerWindow: 1,
            issuanceLimits: VerificationPolicy::DEFAULT_ISSUANCE_LIMITS,
        );
        $service = $this->build(policies: [$policy, Policies::reset()], cache: new InMemoryReadCache($this->clock), reservationSeconds: 30, readCacheTtl: 30);
        $actor = $this->actor();
        $purpose = $this->email();
        $issued = $service->issue($actor, $purpose);
        self::assertInstanceOf(IssuedDTO::class, $issued);

        $reservation = $service->verify($actor, $purpose, $issued->code->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertNotNull($reservation);

        $this->clock->advance('+20 seconds');
        $filled = $service->inspect($actor, $purpose, ReadConsistencyEnum::Cached);
        self::assertCount(1, $filled->liveFlows, 'The reserved flow is shown while its reservation runs.');
        self::assertEquals($issued->code->expiresAt, $filled->liveFlows[0]->expiresAt, 'The view carries the flow\'s expiry, not the reservation\'s end.');

        foreach (['+9 seconds' => 1, '+1 second' => 0, '+1 seconds' => 0] as $step => $live) {
            $this->clock->advance($step);
            $fresh = $service->inspect($actor, $purpose, ReadConsistencyEnum::Fresh);
            self::assertCount($live, $fresh->liveFlows, $step);
            self::assertEquals($fresh, $service->inspect($actor, $purpose, ReadConsistencyEnum::Cached), 'Cached equals Fresh ' . $step);
        }

        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($issued->code->flowId), 'Reads change nothing in the database.');
        self::assertFalse($service->releaseConsumption($reservation), 'The decision is the database\'s: the reservation is over.');
    }

    public function testAConsumerOwnedStartIsNotDroppedByTheLibrary(): void
    {
        $recording = new RecordingCache();
        $service = $this->build(cache: $recording);

        $this->pdo->beginTransaction();
        $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer);
        $this->pdo->commit();

        self::assertSame([], $recording->dropped, 'The library cannot see the consumer\'s commit; the consumer drops.');
    }

    public function testABrokenCacheChangesNoReadAndIsLogged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            /** @param array<mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $broken = new BrokenReadCache();
        $service = $this->build(cache: $broken, logger: $logger);
        $service->startFlow($this->actor(), $this->email());

        $fresh = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh);
        $cached = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);

        self::assertEquals($fresh, $cached);
        self::assertGreaterThan(0, $broken->calls);
        self::assertNotSame([], $logger->messages, 'Every swallowed failure is logged.');
    }

    public function testACacheThatFailsOnlyWhenStoringStillAnswersFromTheDatabase(): void
    {
        $cache = new HookedReadCache(new InMemoryReadCache($this->clock));
        $service = $this->build(cache: $cache);
        $service->startFlow($this->actor(), $this->email());
        $cache->beforePut = static function (): void {
            throw new VerificationInfrastructureException('The write to the cache failed.');
        };

        $cached = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);

        self::assertEquals($service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh), $cached);
        self::assertTrue($cached->isLive());
    }

    public function testTheCacheLifetimeIsValidated(): void
    {
        $refused = 0;

        foreach ([0, 301] as $ttl) {
            try {
                $this->build(readCacheTtl: $ttl);
            } catch (InvalidValueException) {
                ++$refused;
            }
        }

        self::assertSame(2, $refused);
        self::assertInstanceOf(CoreVerificationService::class, $this->build(readCacheTtl: 300));
        self::assertInstanceOf(CoreVerificationService::class, $this->build(readCacheTtl: 1));
    }

    public function testACachedViewIsReadAgainstTheClockForExpiryAndTheNextStart(): void
    {
        $cache = new InMemoryReadCache($this->clock);
        $service = $this->build(cache: $cache, readCacheTtl: 300);
        $started = $service->startFlow($this->actor(), $this->email());
        self::assertInstanceOf(StartedDTO::class, $started);

        $this->clock->advance('+30 seconds');
        $early = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);
        self::assertTrue($early->isLive());
        self::assertNotNull($early->nextStartAllowedAt, 'The ladder step is still running.');

        $this->clock->advance('+31 seconds');
        $later = $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);
        self::assertNull($later->nextStartAllowedAt, 'The entry is alive but the instant has passed: the clock answers.');
        self::assertTrue($later->isLive());

        // The policy lifetime of a flow is 600 s; the entry stored at 570 s lives until 870 s, so it outlives the flow.
        $this->clock->advance('+509 seconds');
        $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);
        $this->clock->advance('+40 seconds');
        self::assertFalse($service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached)->isLive(), 'A flow that expired is not served from the entry.');
        self::assertEquals(
            $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh),
            $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached),
        );
    }

    public function testTheGenerationIsObservedBeforeTheDatabaseIsRead(): void
    {
        $counting = IntegrationDatabase::connect(CountingPdo::class);
        self::assertInstanceOf(CountingPdo::class, $counting);
        $cache = new HookedReadCache(new InMemoryReadCache($this->clock));
        $service = $this->build(cache: $cache, pdo: $counting);
        $statements = null;
        $cache->onBegin = static function () use ($counting, &$statements): void {
            $statements = $counting->statements;
        };

        $before = $counting->statements;
        $service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);

        self::assertSame($before, $statements, 'beginRead ran before the first database statement of the read.');
        self::assertGreaterThan($before, $counting->statements, 'The read did reach the database.');
    }

    /**
     * Runs one scenario of decisions and returns what a consumer could observe, with every instant relative to the
     * scenario's start, so the three runs are comparable.
     *
     * @return list<string>
     */
    private function scenario(CoreVerificationService $service, string $id): array
    {
        $actor = $this->actor($id);
        $zero = $this->clock->now()->getTimestamp();
        $log = [];
        $show = static function (FlowViewDTO $view) use ($zero): string {
            return json_encode([
                array_map(static fn($f): array => [$f->expiresAt->getTimestamp() - $zero, $f->flowAttemptsRemaining], $view->liveFlows),
                $view->exhausted,
                $view->nextStartAllowedAt === null ? null : $view->nextStartAllowedAt->getTimestamp() - $zero,
            ], JSON_THROW_ON_ERROR);
        };
        $outcome = function (callable $operation) use (&$log): mixed {
            try {
                $result = $operation();
                $log[] = get_debug_type($result);

                return $result;
            } catch (Throwable $exception) {
                $log[] = $exception::class . ':' . ($exception instanceof \Maatify\Verification\Exception\VerificationRateLimitedException ? $exception->retryAfterSeconds : '');

                return null;
            }
        };
        $inspect = function () use ($service, $actor, $show, &$log): void {
            $log[] = 'F' . $show($service->inspect($actor, $this->email(), ReadConsistencyEnum::Fresh));
            $log[] = 'C' . $show($service->inspect($actor, $this->email(), ReadConsistencyEnum::Cached));
        };

        $inspect();
        $issued = $outcome(fn() => $service->issue($actor, $this->email()));
        $inspect();
        $good = $issued instanceof \Maatify\Verification\DTO\IssuedDTO ? $issued->code->reveal() : '000000';
        $outcome(fn() => $service->verify($actor, $this->email(), $this->wrong($good)));
        $inspect();
        $again = $outcome(fn() => $service->startFlow($actor, $this->email()));
        $log[] = $again instanceof CooldownActiveDTO ? 'wait' . $again->retryAfterSeconds : 'other';
        $inspect();
        $ok = $outcome(fn() => $service->verify($actor, $this->email(), $good));
        $log[] = $ok === null ? 'none' : 'ok';
        $inspect();
        $this->clock->advance('+2 minutes');
        $second = $outcome(fn() => $service->issue($actor, $this->email()));
        $good2 = $second instanceof \Maatify\Verification\DTO\IssuedDTO ? $second->code->reveal() : '000000';
        $inspect();
        $held = $outcome(fn() => $service->verify($actor, $this->email(), $good2, mode: ConsumeModeEnum::TransactionalConsume));
        $inspect();

        if ($held instanceof VerificationSuccessDTO && $held->reservation !== null) {
            $this->pdo->beginTransaction();
            $handle = $service->finalizeConsumption($held->reservation);
            $this->pdo->commit();
            $handle->invalidate();
            $log[] = 'finalized';
        }

        $inspect();
        $this->clock->advance('+30 minutes');
        $outcome(fn() => $service->issue($actor, $this->email()));
        $inspect();
        $outcome(fn() => $service->invalidateAllFor($actor, $this->email()));
        $inspect();

        return $log;
    }

    public function testEveryDecisionAndViewIsTheSameWithTheCacheOffOnAndBroken(): void
    {
        $off = $this->scenario($this->build(), '71');
        $on = $this->scenario($this->build(cache: new InMemoryReadCache($this->clock)), '72');
        $broken = $this->scenario($this->build(cache: new BrokenReadCache()), '73');

        self::assertGreaterThan(20, count($off), 'The scenario must really run.');
        self::assertSame($off, $on, 'A working cache changes a decision or a view.');
        self::assertSame($off, $broken, 'A broken cache changes a decision or a view.');
    }

    public function testEveryDecisionAndViewIsTheSameWithARealRedisCacheAndWithRedisDown(): void
    {
        $client = RespClient::fromEnvironment();
        $client->flushAll();
        $prefix = 'it:' . bin2hex(random_bytes(6)) . ':';

        $off = $this->scenario($this->build(), '81');
        $redis = $this->scenario($this->build(cache: Fixtures::cache($client, $prefix)), '82');
        $down = $this->scenario($this->build(cache: Fixtures::cache(new RespClient('127.0.0.1', 1, 0.2), $prefix)), '83');

        self::assertSame($off, $redis, 'A working Redis cache changes a decision or a view.');
        self::assertSame($off, $down, 'Redis down changes a decision or a view: the database must carry on alone.');
        self::assertNotSame([], $client->command('KEYS', $prefix . '*'), 'The working Redis cache was really used.');
    }
}
