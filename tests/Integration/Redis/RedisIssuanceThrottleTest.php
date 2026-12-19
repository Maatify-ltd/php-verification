<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Engine\CoreVerificationService;
use Maatify\Verification\Enum\ErasureStatus;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Persistence\Tables;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Result\CooldownActive;
use Maatify\Verification\Result\Started;
use Maatify\Verification\Tests\Integration\Engine\EngineTestCase;
use Maatify\Verification\Tests\Support\Pipes;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\Redis\RedisIssuanceThrottle;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;
use Throwable;

/**
 * A Redis issuance throttle under the D10 contract (design D17): atomic consumption between real processes, no
 * refund, fail closed, erasable, and in the engine where the ladder and the floor stay in the database.
 */
final class RedisIssuanceThrottleTest extends EngineTestCase
{
    private RespClient $redis;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = RespClient::fromEnvironment();
        $this->redis->command('FLUSHALL');
        $this->prefix = 'it:' . bin2hex(random_bytes(6)) . ':';
    }

    private function throttle(?RespClient $client = null, int $perWindow = 3, ?int $window = null): RedisIssuanceThrottle
    {
        return new RedisIssuanceThrottle(
            $client ?? $this->redis,
            $this->clock,
            new VerificationPolicyRegistry([Policies::email(limits: $window === null ? [3600 => $perWindow] : [$window => $perWindow]), Policies::reset()]),
            $this->prefix,
        );
    }

    private function consume(IssuanceThrottleInterface $throttle, string $id = '42', string $purpose = 'email_verification'): ?int
    {
        try {
            $throttle->assertAllowed(new ActorType('customer'), $id, new VerificationPurpose($purpose));

            return null;
        } catch (VerificationRateLimitedException $exception) {
            return $exception->retryAfterSeconds;
        }
    }

    public function testItAllowsTheLimitThenRefusesWithTheExactWaitAndAllowsAgainWhenTheWindowPasses(): void
    {
        $throttle = $this->throttle();

        self::assertNull($this->consume($throttle));
        $this->clock->advance('+10 minutes');
        self::assertNull($this->consume($throttle));
        $this->clock->advance('+10 minutes');
        self::assertNull($this->consume($throttle));

        $this->clock->advance('+10 minutes');
        self::assertSame(1800, $this->consume($throttle), 'The oldest entry leaves the hour 30 minutes from now.');

        $this->clock->advance('+30 minutes');
        self::assertNull($this->consume($throttle), 'The oldest entry has left the window.');
        self::assertSame(600, $this->consume($throttle), 'Now the second one is the oldest inside.');
    }

    public function testARefusedCallConsumesNothingAndALimitIsPerActorAndPurpose(): void
    {
        $throttle = $this->throttle(perWindow: 1);
        self::assertNull($this->consume($throttle));
        $first = $this->consume($throttle);
        $this->clock->advance('+1 minute');
        $second = $this->consume($throttle);

        self::assertSame(3600, $first);
        self::assertSame(3540, $second, 'Refusals did not push the window forward.');
        self::assertNull($this->consume($throttle, '43'), 'Another actor has its own window.');
        self::assertNull($this->consume($throttle, '42', 'password_reset'), 'Another purpose has its own window.');
    }

    public function testASubSecondWindowIsHonouredAtMillisecondResolution(): void
    {
        $throttle = $this->throttle(perWindow: 1, window: 1);

        self::assertNull($this->consume($throttle));
        self::assertSame(1, $this->consume($throttle), 'A wait under a second is reported as one second.');
        $this->clock->advance('+1 second');
        self::assertNull($this->consume($throttle));
    }

    public function testAnUnreachableBackendFailsClosed(): void
    {
        $dead = $this->throttle(new RespClient('127.0.0.1', 1, 0.2));

        try {
            $this->consume($dead);
            self::fail('A throttle that cannot answer let the call through.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(VerificationInfrastructureException::class, $exception);
        }
    }

    public function testEraseRemovesEverythingForTheActorAndIsIdempotent(): void
    {
        $throttle = $this->throttle(perWindow: 1);
        $this->consume($throttle);
        $this->consume($throttle, '42', 'password_reset');
        self::assertNotNull($this->consume($throttle));

        $throttle->eraseActor(new ActorType('customer'), '42');
        $throttle->eraseActor(new ActorType('customer'), '42');

        self::assertSame([], $this->redis->command('KEYS', $this->prefix . '*'), 'Nothing keyed by the actor id remains.');
        self::assertNull($this->consume($throttle));
    }

    public function testConcurrentProcessesCannotBothPassWhenEitherExhaustsTheLimit(): void
    {
        $script = dirname(__DIR__) . '/Support/redis-throttle-child.php';
        $gate = sys_get_temp_dir() . '/redis-gate-' . bin2hex(random_bytes(6));
        mkdir($gate);
        $children = [];

        for ($i = 0; $i < 10; ++$i) {
            $job = json_encode([
                'host' => (string) getenv('VERIFICATION_INTEGRATION_REDIS_HOST'),
                'port' => (int) getenv('VERIFICATION_INTEGRATION_REDIS_PORT'),
                'prefix' => $this->prefix,
                'gate' => $gate,
            ], JSON_THROW_ON_ERROR);
            $pipes = [];
            $process = proc_open([PHP_BINARY, $script, $job], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $children[] = [$process, $pipes];
        }

        for ($waited = 0; count(glob($gate . '/ready-*') ?: []) < 10 && $waited < 20000; ++$waited) {
            usleep(1000);
        }

        self::assertCount(10, glob($gate . '/ready-*') ?: [], 'Every child must be connected before the start.');
        touch($gate . '/go');
        $verdicts = [];

        foreach ($children as [$process, $pipes]) {
            $verdicts[] = trim(Pipes::read($pipes, 1));
            $error = Pipes::read($pipes, 2);
            self::assertSame(0, proc_close($process), 'A child failed: ' . $error);
        }

        array_map('unlink', glob($gate . '/*') ?: []);
        rmdir($gate);
        $counts = array_count_values($verdicts);

        self::assertSame(3, $counts['allowed'] ?? 0, 'Exactly the limit passes: ' . implode(',', $verdicts));
        self::assertSame(7, $counts['limited'] ?? 0);
    }

    public function testInTheEngineAnAllowedCallIsNeverRefunded(): void
    {
        $service = $this->build(throttle: $this->throttle(perWindow: 1));

        self::assertInstanceOf(Started::class, $service->startFlow($this->actor(), $this->email()));
        self::assertSame(1, $service->invalidateAllFor($this->actor(), $this->email())->flowsInvalidated);

        $this->clock->advance('+2 minutes');
        $refused = $this->thrown(fn() => $service->startFlow($this->actor(), $this->email()));

        self::assertSame(VerificationRateLimitedException::class, $refused, 'The first call stays consumed although its flow ended: a throttle never refunds.');
        self::assertSame(1, $this->tableCount(Tables::LEDGER), 'A refused call created nothing.');
    }

    public function testInTheEngineTheLadderStaysInTheDatabaseWhateverTheThrottleAllows(): void
    {
        $service = $this->build(throttle: $this->throttle(perWindow: 100));

        self::assertInstanceOf(Started::class, $service->startFlow($this->actor(), $this->email()));
        $service->invalidateAllFor($this->actor(), $this->email());

        $again = $service->startFlow($this->actor(), $this->email());

        self::assertInstanceOf(CooldownActive::class, $again, 'A permissive Redis throttle does not disable the cooldown ladder.');
        self::assertSame(60, $again->retryAfterSeconds);
    }

    public function testInTheEngineAFailingBackendCreatesNothing(): void
    {
        $service = $this->build(throttle: $this->throttle(new RespClient('127.0.0.1', 1, 0.2)));

        $thrown = $this->thrown(fn() => $service->startFlow($this->actor(), $this->email()));

        self::assertSame(VerificationInfrastructureException::class, $thrown);
        self::assertSame(0, $this->tableCount(Tables::LEDGER));
        self::assertSame(0, $this->tableCount(Tables::SCOPES), 'Nothing was created: the call failed before the transaction.');
    }

    public function testEraseActorReportsAndClearsTheRedisThrottle(): void
    {
        $service = $this->build(throttle: $this->throttle());
        $service->startFlow($this->actor(), $this->email());
        self::assertNotSame([], $this->redis->command('KEYS', $this->prefix . '*'));

        $report = $service->eraseActor($this->actor());

        self::assertSame(ErasureStatus::Erased, $report->throttle);
        self::assertSame([], $this->redis->command('KEYS', $this->prefix . '*'));
        self::assertInstanceOf(CoreVerificationService::class, $service);
    }

    private function tableCount(string $table): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }
}
