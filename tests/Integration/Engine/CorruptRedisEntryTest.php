<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Adapter\Redis\RedisReadCache;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Tests\Support\CollectingLogger;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use stdClass;

/**
 * A corrupt Redis entry on the engine, with a real MariaDB and a real Redis: the entry carries the current generation
 * and the database holds a live flow, so an empty or altered view served from the cache would show. A corrupt entry
 * is a cache failure: `inspect(Cached)` logs it and answers from the database, equal to `Fresh`. A valid entry of
 * the current generation is served from the cache.
 */
final class CorruptRedisEntryTest extends EngineTestCase
{
    private RespClient $client;

    private string $prefix;

    private RedisReadCache $cache;

    private CollectingLogger $logger;

    private CoreVerificationService $cached;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = RespClient::fromEnvironment();
        $this->prefix = 'it:' . bin2hex(random_bytes(6)) . ':';
        $this->cache = Fixtures::cache($this->client, $this->prefix);
        $this->logger = new CollectingLogger();
        $this->cached = $this->build(cache: $this->cache, logger: $this->logger);
        self::assertInstanceOf(IssuedDTO::class, $this->cached->issue($this->actor(), $this->email()));
    }

    protected function tearDown(): void
    {
        $keys = $this->client->command('KEYS', $this->prefix . '*');

        foreach (is_array($keys) ? $keys : [] as $key) {
            if (is_string($key)) {
                $this->client->command('DEL', $key);
            }
        }

        parent::tearDown();
    }

    /**
     * Stores `$fields` (with the current generation) as the actor's email entry.
     *
     * @param array<string, mixed> $fields
     */
    private function store(array $fields): void
    {
        $generation = $this->cache->beginRead($this->actor())->generation;
        $json = json_encode(['g' => $generation] + $fields, JSON_THROW_ON_ERROR);
        $this->client->command('SET', $this->prefix . 'e:' . $this->actor()->canonical() . ':' . $this->email()->value, $json, 'EX', 60);
    }

    private function expiry(): string
    {
        return $this->cached->inspect($this->actor(), $this->email())->liveFlows[0]->expiresAt->format('Y-m-d\TH:i:s.u');
    }

    private function flowId(): int
    {
        return $this->cached->inspect($this->actor(), $this->email())->liveFlows[0]->flowId->value;
    }

    private function assertTheDatabaseAnswers(string $case): void
    {
        $this->logger->lines = [];
        $fresh = $this->cached->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh);
        self::assertCount(1, $fresh->liveFlows, 'The database holds a live flow.');
        self::assertEquals($fresh, $this->cached->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached), $case);
        self::assertContains('warning: The read cache failed; the database is read instead.', $this->logger->lines, $case . ': reported as a cache failure.');
    }

    public function testANullByteInACachedTimeFallsBackToTheDatabase(): void
    {
        $this->store(['l' => [], 'x' => false, 'n' => "2026-06-01T10:00:00.000000\0"]);
        $this->assertTheDatabaseAnswers('null byte in the start time');

        $this->store(['l' => [[$this->flowId(), $this->expiry() . "\0", 3]], 'x' => false, 'n' => null]);
        $this->assertTheDatabaseAnswers('null byte in the flow time');
    }

    public function testFlowsWrittenAsAnObjectFallBackToTheDatabase(): void
    {
        $this->store(['l' => new stdClass(), 'x' => false, 'n' => null]);
        $this->assertTheDatabaseAnswers('an empty object for the flows');

        $this->store(['l' => [(object) ['0' => $this->flowId(), '1' => $this->expiry(), '2' => 99]], 'x' => false, 'n' => null]);
        $this->assertTheDatabaseAnswers('a row written as an object with numeric keys');
    }

    public function testAValidEntryOfTheCurrentGenerationIsServedFromTheCache(): void
    {
        $this->store(['l' => [[$this->flowId(), $this->expiry(), 99]], 'x' => false, 'n' => null]);
        $this->logger->lines = [];

        $view = $this->cached->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached);

        self::assertSame(99, $view->liveFlows[0]->flowAttemptsRemaining ?? null, 'The entry was served, not the database (3 attempts left).');
        self::assertSame([], $this->logger->lines);
    }
}
