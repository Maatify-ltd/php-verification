<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Tests\Integration\Engine\EngineTestCase;
use Maatify\Verification\Tests\Support\Redis\Endpoint;
use Maatify\Verification\Tests\Support\Redis\FlakyClient;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\Tests\Support\Redis\RespScriptClient;

/**
 * Plan 4a items 4, 5 and 7 through the real engine, for what the whole-outage test does not reach: one Redis
 * operation failing in the middle of a call (`beginRead`, `put`, the invalidation after commit), a stale view after a
 * failed invalidation until its lifetime ends, and everything that lives in the database surviving the loss of Redis.
 */
final class RedisLayerEngineFailureTest extends EngineTestCase
{
    private RespClient $redis;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = Endpoint::resp();
        $this->redis->flushAll();
        $this->prefix = 'it:' . bin2hex(random_bytes(6)) . ':';
    }

    private function entries(): int
    {
        $keys = $this->redis->command('KEYS', $this->prefix . 'e:*');

        return is_array($keys) ? count($keys) : 0;
    }

    /**
     * The three cache operations, told apart by the number of keys their script gets (1, 2, 3) and by the DEL of erasure.
     *
     * @param array<mixed> $keys
     */
    private static function isBeginRead(string $script, array $keys): bool
    {
        return count($keys) === 1 && !str_contains($script, "'DEL'");
    }

    /** @param array<mixed> $keys */
    private static function isPut(string $script, array $keys): bool
    {
        return count($keys) === 3 && str_contains($script, "'SADD'");
    }

    private static function isInvalidation(string $script): bool
    {
        return str_contains($script, "'DEL'");
    }

    public function testAFailureInTheMiddleOfAReadOrAfterACommitNeverChangesWhatTheEngineAnswers(): void
    {
        $logger = new \Maatify\Verification\Tests\Support\WarningLogger();
        $client = new FlakyClient(new RespScriptClient($this->redis));
        $service = $this->build(cache: Fixtures::cache($client, $this->prefix), logger: $logger);
        $actor = $this->actor('601');
        self::assertInstanceOf(IssuedDTO::class, $service->issue($actor, $this->email()));
        $fresh = $service->inspect($actor, $this->email(), ReadConsistencyEnum::Fresh);

        // beginRead fails: nothing is stored for this read and the answer is the database's.
        $client->failWhen = static fn(string $script, array $keys): bool => self::isBeginRead($script, $keys);
        self::assertEquals($fresh, $service->inspect($actor, $this->email(), ReadConsistencyEnum::Cached), 'beginRead failed: answered from the database');
        self::assertSame(0, $this->entries(), 'and nothing was stored');

        // put fails (once, never replayed): the same answer, still nothing stored.
        $client->failWhen = static fn(string $script, array $keys): bool => self::isPut($script, $keys);
        $before = $client->attempts;
        self::assertEquals($fresh, $service->inspect($actor, $this->email(), ReadConsistencyEnum::Cached), 'put failed: answered from the database');
        self::assertSame(0, $this->entries());
        self::assertSame(3, $client->attempts - $before, 'beginRead, get and one put attempt: the failed put is not retried');
        self::assertContains('beginRead', $logger->warnings);
        self::assertContains('put', $logger->warnings);

        // Redis works again: the next read refills it.
        $client->failWhen = null;
        self::assertEquals($fresh, $service->inspect($actor, $this->email(), ReadConsistencyEnum::Cached));
        self::assertSame(1, $this->entries(), 'the cache refilled after the failures');

        // The invalidation after the commit fails: the call still succeeds, the decision stands, Fresh sees it.
        $client->failWhen = static fn(string $script): bool => self::isInvalidation($script);
        $report = $service->invalidateAllFor($actor, $this->email());
        self::assertTrue($report->cacheCleanupFailed, 'the failed drop is reported, not hidden');
        self::assertSame([], $service->inspect($actor, $this->email(), ReadConsistencyEnum::Fresh)->liveFlows, 'the flows are ended in the database');
    }

    public function testAnEntryServedAfterAFailedInvalidationEndsByItsLifetimeWhileFreshAndDecisionsAreUnaffected(): void
    {
        $client = new FlakyClient(new RespScriptClient($this->redis));
        $service = $this->build(cache: Fixtures::cache($client, $this->prefix), readCacheTtl: 3);
        $actor = $this->actor('602');
        $service->issue($actor, $this->email());
        self::assertCount(1, $service->inspect($actor, $this->email(), ReadConsistencyEnum::Cached)->liveFlows, 'the entry is cached with the live flow');

        $client->failWhen = static fn(string $script): bool => self::isInvalidation($script);
        $service->invalidateAllFor($actor, $this->email());
        $client->failWhen = null;

        self::assertCount(1, $service->inspect($actor, $this->email(), ReadConsistencyEnum::Cached)->liveFlows, 'Redis is back, and the old entry is still displayed (documented: display only)');
        self::assertSame([], $service->inspect($actor, $this->email(), ReadConsistencyEnum::Fresh)->liveFlows, 'Fresh is unaffected');
        self::assertInstanceOf(CooldownActiveDTO::class, $service->startFlow($actor, $this->email()), 'and every decision is the database\'s: the ladder still refuses a new flow, exactly as without a cache');

        // The entry lives 3 seconds: the displays above have a wide margin to stay inside it, and 4 seconds is a full second past it.
        sleep(4);
        self::assertEquals($service->inspect($actor, $this->email(), ReadConsistencyEnum::Fresh), $service->inspect($actor, $this->email(), ReadConsistencyEnum::Cached), 'the stale entry ended by its lifetime: Cached equals Fresh again');
    }

    public function testTheLadderTheFloorAndTheGuessBudgetSurviveTheLossOfRedis(): void
    {
        $service = $this->build(throttle: Fixtures::throttle($this->redis, $this->prefix . 't:'), cache: Fixtures::cache($this->redis, $this->prefix . 'c:'));
        $actor = $this->actor('603');

        // Floor: a released issuance shortens the ladder, but the floor of its start still holds.
        $first = $service->issue($actor, $this->email());
        self::assertInstanceOf(IssuedDTO::class, $first);
        $this->clock->advance('+60 seconds');
        $second = $service->issue($actor, $this->email());
        self::assertInstanceOf(IssuedDTO::class, $second);
        self::assertTrue($service->releaseIssuance($second->code));
        $this->redis->flushAll();
        $afterLoss = $service->startFlow($actor, $this->email());
        self::assertInstanceOf(CooldownActiveDTO::class, $afterLoss, 'with every Redis count lost, the ladder and the floor in the database still refuse');
        self::assertSame(60, $afterLoss->retryAfterSeconds);

        // Guess budget: five failures across two flows use the whole budget; losing Redis gives none of it back.
        $this->clock->advance('+3600 seconds');
        $flow = $service->issue($actor, $this->email());
        self::assertInstanceOf(IssuedDTO::class, $flow);
        $this->thrown(fn() => $service->verify($actor, $this->email(), $this->wrong($flow->code->reveal())));
        $this->thrown(fn() => $service->verify($actor, $this->email(), $this->wrong($flow->code->reveal())));
        $this->clock->advance('+60 seconds');
        $next = $service->issue($actor, $this->email());
        self::assertInstanceOf(IssuedDTO::class, $next);

        for ($i = 0; $i < 3; ++$i) {
            $this->thrown(fn() => $service->verify($actor, $this->email(), $this->wrong($next->code->reveal())));
        }

        $this->redis->flushAll();
        $this->expectBudgetExhausted(fn() => $service->verify($actor, $this->email(), $next->code->reveal()));
    }

    private function expectBudgetExhausted(callable $operation): void
    {
        self::assertSame(VerificationBudgetExhaustedException::class, $this->thrown($operation), 'the exhausted budget lives in the database and refuses even the correct code');
    }
}
