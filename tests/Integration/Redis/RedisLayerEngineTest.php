<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Enum\ErasureStatus;
use Maatify\Verification\Enum\ReadConsistency;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Result\CooldownActive;
use Maatify\Verification\Result\Started;
use Maatify\Verification\Tests\Integration\Engine\EngineTestCase;
use Maatify\Verification\Tests\Support\Redis\Endpoint;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;

/**
 * The Redis layer inside the real engine (design 3.2 أ, ج, و; plan 4أ items 3, 5, 10): the two adapters are
 * independent of each other in one engine, the erase report stays truthful, a flush costs only what is documented,
 * and no secret ever reaches Redis. The engine is built exactly as a consumer would build it: two optional
 * constructor arguments.
 */
final class RedisLayerEngineTest extends EngineTestCase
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

    private function dead(): RespClient
    {
        return new RespClient('127.0.0.1', 1, 0.2);
    }

    /** @return array<string, VerificationReadCacheInterface|null> */
    private function caches(): array
    {
        return ['off' => null, 'redis' => Fixtures::cache($this->redis, $this->prefix . 'c:'), 'redis down' => Fixtures::cache($this->dead(), $this->prefix . 'c:')];
    }

    /** @return array<string, IssuanceThrottleInterface|null> */
    private function throttles(): array
    {
        return ['default' => null, 'redis' => Fixtures::throttle($this->redis, $this->prefix . 't:'), 'redis down' => Fixtures::throttle($this->dead(), $this->prefix . 't:')];
    }

    public function testEveryCombinationOfCacheAndThrottleBehavesIndependently(): void
    {
        $id = 100;

        foreach ($this->caches() as $cacheName => $cache) {
            foreach ($this->throttles() as $throttleName => $throttle) {
                ++$id;
                $service = $this->build(throttle: $throttle, cache: $cache);
                $actor = $this->actor((string) $id);
                $label = 'cache ' . $cacheName . ' / throttle ' . $throttleName;

                if ($throttleName === 'redis down') {
                    self::assertSame(VerificationInfrastructureException::class, $this->thrown(fn() => $service->startFlow($actor, $this->email())), $label . ': the throttle fails closed whatever the cache is');

                    continue;
                }

                self::assertInstanceOf(Started::class, $service->startFlow($actor, $this->email()), $label . ': the cache never changes a decision');
                $fresh = $service->inspect($actor, $this->email(), ReadConsistency::Fresh);
                $first = $service->inspect($actor, $this->email(), ReadConsistency::Cached);
                $second = $service->inspect($actor, $this->email(), ReadConsistency::Cached);

                self::assertEquals($fresh, $first, $label . ': a Cached read equals a Fresh read');
                self::assertEquals($fresh, $second, $label);
            }
        }
    }

    public function testEraseActorReportsTheTruthAboutBothRedisComponents(): void
    {
        $complete = $this->build(throttle: Fixtures::throttle($this->redis, $this->prefix . 't:'), cache: Fixtures::cache($this->redis, $this->prefix . 'c:'));
        $actor = $this->actor('201');
        $complete->startFlow($actor, $this->email());
        $complete->inspect($actor, $this->email(), ReadConsistency::Cached);

        $report = $complete->eraseActor($actor);

        self::assertSame(ErasureStatus::Erased, $report->cache);
        self::assertSame(ErasureStatus::Erased, $report->throttle);
        self::assertTrue($report->isComplete());
        self::assertSame([], $this->redis->command('KEYS', $this->prefix . '*'));

        $incomplete = ['complete' => false, 'retired' => []];
        $partial = $this->build(throttle: Fixtures::throttle($this->redis, $this->prefix . 't:', null, $incomplete), cache: Fixtures::cache($this->redis, $this->prefix . 'c:', $incomplete));
        $other = $this->actor('202');
        $partial->startFlow($other, $this->email());

        $unproven = $partial->eraseActor($other);

        self::assertSame(ErasureStatus::Failed, $unproven->cache, 'A history that is not attested complete is never reported as erased.');
        self::assertSame(ErasureStatus::Failed, $unproven->throttle);
        self::assertFalse($unproven->isComplete());
    }

    public function testACorruptRedisEntryIsLoggedAndTheDatabaseAnswersTheSameView(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $cache = Fixtures::cache($this->redis, $this->prefix . 'c:');
        $service = $this->build(cache: $cache, logger: $logger);
        $actor = $this->actor('501');
        $service->startFlow($actor, $this->email());
        $fresh = $service->inspect($actor, $this->email(), ReadConsistency::Fresh);
        $service->inspect($actor, $this->email(), ReadConsistency::Cached);

        $keys = $this->redis->command('KEYS', $this->prefix . 'c:e:*');
        self::assertIsArray($keys);
        self::assertNotSame([], $keys);

        foreach ($keys as $key) {
            self::assertIsString($key);
            $stored = $this->redis->command('GET', $key);
            self::assertIsString($stored);
            $this->redis->command('SET', $key, str_replace('"x":false', '"x":"corrupt"', $stored), 'EX', 60);
        }

        $served = $service->inspect($actor, $this->email(), ReadConsistency::Cached);

        self::assertEquals($fresh, $served, 'The view comes from the database, equal to the fresh one.');
        self::assertNotSame([], $logger->warnings, 'The corrupt entry was logged as a cache failure, not served and not silently missed.');
    }

    public function testAFlushCostsOnlyTheRedisCountsAndTheLadderStaysInTheDatabase(): void
    {
        $service = $this->build(throttle: Fixtures::throttle($this->redis, $this->prefix . 't:'), cache: Fixtures::cache($this->redis, $this->prefix . 'c:'));
        $actor = $this->actor('301');
        self::assertInstanceOf(Started::class, $service->startFlow($actor, $this->email()));
        $service->invalidateAllFor($actor, $this->email());

        $this->redis->flushAll();

        $again = $service->startFlow($actor, $this->email());
        self::assertInstanceOf(CooldownActive::class, $again, 'The cooldown ladder lives in the database and survives a Redis flush.');
        self::assertSame(60, $again->retryAfterSeconds);
    }

    public function testNothingSecretEverReachesRedis(): void
    {
        $service = $this->build(throttle: Fixtures::throttle($this->redis, $this->prefix . 't:'), cache: Fixtures::cache($this->redis, $this->prefix . 'c:'));
        $actor = $this->actor('401');
        $issued = $service->issue($actor, $this->email());
        $service->inspect($actor, $this->email(), ReadConsistency::Cached);

        $dump = $this->dump();

        self::assertNotSame('', $dump, 'Redis really held data.');
        self::assertInstanceOf(\Maatify\Verification\Result\Issued::class, $issued);
        self::assertStringNotContainsString($issued->code->reveal(), $dump, 'The code is never stored in Redis.');
        self::assertStringNotContainsString($issued->code->fingerprint(), $dump, 'Nor its fingerprint.');
        self::assertStringNotContainsString(str_repeat('k', 32), $dump, 'Nor any key material.');
        self::assertStringContainsString('401', $dump, 'The actor id is in the keys: that is exactly why erasure must reach them.');
    }

    /** Every key and value on the disposable server, as one string. */
    private function dump(): string
    {
        $keys = $this->redis->command('KEYS', '*');
        $dump = '';

        foreach (is_array($keys) ? $keys : [] as $key) {
            $name = is_string($key) ? $key : '';
            $value = match ($this->redis->command('TYPE', $name)) {
                'string' => $this->redis->command('GET', $name),
                'zset' => $this->redis->command('ZRANGE', $name, 0, -1),
                'set' => $this->redis->command('SMEMBERS', $name),
                default => '',
            };
            $dump .= $name . "\n" . json_encode($value, JSON_THROW_ON_ERROR) . "\n";
        }

        return $dump;
    }
}
