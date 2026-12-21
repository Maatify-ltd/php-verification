<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Integration\Engine\EngineTestCase;
use Maatify\Verification\Tests\Support\Pipes;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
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
        $this->redis->flushAll();
        $this->prefix = 'it:' . bin2hex(random_bytes(6)) . ':';
    }

    private function throttle(?RespClient $client = null, int $perWindow = 3, ?int $window = null): RedisIssuanceThrottle
    {
        return Fixtures::throttle(
            $client ?? $this->redis,
            $this->prefix,
            new VerificationPolicyRegistry([Policies::email(limits: $window === null ? [3600 => $perWindow] : [$window => $perWindow]), Policies::reset()]),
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

    /**
     * The window is Redis's own clock, so these tests wait in real time. The reference instant is taken AFTER the first
     * call returned: the stored entry is then older than the reference, so "the window has passed" can only err towards
     * passed, whatever the load. Entries are spaced a full second apart inside a three-second window, so the assertion
     * that a later entry is still inside has a margin of nearly a second, not a few tenths.
     */
    public function testItAllowsTheLimitThenRefusesWithTheWaitAndAllowsAgainWhenTheWindowReallyPasses(): void
    {
        $throttle = $this->throttle(perWindow: 2, window: 3);

        self::assertNull($this->consume($throttle));
        $start = microtime(true);
        sleep(1);
        self::assertNull($this->consume($throttle));

        $wait = $this->consume($throttle);
        self::assertContains($wait, [1, 2, 3], 'The oldest entry leaves about two seconds from now: reported rounded up.');

        usleep((int) max(0, (3.1 - (microtime(true) - $start)) * 1_000_000));
        self::assertNull($this->consume($throttle), 'The oldest entry has really left the window.');
        self::assertNotNull($this->consume($throttle), 'The second one and the new one are inside: the limit holds again.');
    }

    public function testARefusedCallConsumesNothingAndALimitIsPerActorAndPurpose(): void
    {
        $throttle = $this->throttle(perWindow: 1, window: 2);
        self::assertNull($this->consume($throttle));
        $start = microtime(true);
        self::assertNotNull($this->consume($throttle));
        usleep(400_000);
        self::assertNotNull($this->consume($throttle));

        self::assertNull($this->consume($throttle, '43'), 'Another actor has its own window.');
        self::assertNull($this->consume($throttle, '42', 'password_reset'), 'Another purpose has its own window.');

        usleep((int) max(0, (2.1 - (microtime(true) - $start)) * 1_000_000));
        self::assertNull($this->consume($throttle), 'The refusals were not recorded: the window of the one allowed call is what ended.');
    }

    public function testAMinimalWindowIsHonouredInRealTime(): void
    {
        $throttle = $this->throttle(perWindow: 1, window: 1);

        self::assertNull($this->consume($throttle));
        self::assertSame(1, $this->consume($throttle), 'A wait under a second is reported as one second.');
        usleep(1_150_000);
        self::assertNull($this->consume($throttle));
    }

    /** F10-R1-01 witnesses: whatever the application clock says, the window is Redis's own time. */
    public function testAnApplicationClockThatJumpsForwardNeverReopensTheWindow(): void
    {
        $service = $this->build(throttle: $this->throttle(perWindow: 1));

        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email()));
        $service->invalidateAllFor($this->actor(), $this->email());
        $this->clock->advance('+3 hours');

        self::assertSame(VerificationRateLimitedException::class, $this->thrown(fn() => $service->startFlow($this->actor(), $this->email())), 'Three application hours are not three Redis hours.');
    }

    public function testAFrozenOrOffsetApplicationClockNeitherLosesNorKeepsAttempts(): void
    {
        $service = $this->build(throttle: $this->throttle(perWindow: 1, window: 2));
        $this->clock->advance('-90 days');

        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email()));
        $service->invalidateAllFor($this->actor(), $this->email());
        self::assertSame(VerificationRateLimitedException::class, $this->thrown(fn() => $service->startFlow($this->actor(), $this->email())), 'Frozen far in the past, the attempt still counts.');

        usleep(2_200_000);
        $this->clock->advance('+2 minutes');
        self::assertSame(1, $this->tableCount(Tables::LEDGER), 'The refusal created nothing.');
        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email()), 'Two real seconds passed, so the window really reopened.');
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

        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email()));
        self::assertSame(1, $service->invalidateAllFor($this->actor(), $this->email())->flowsInvalidated);

        $this->clock->advance('+2 minutes');
        $refused = $this->thrown(fn() => $service->startFlow($this->actor(), $this->email()));

        self::assertSame(VerificationRateLimitedException::class, $refused, 'The first call stays consumed although its flow ended: a throttle never refunds.');
        self::assertSame(1, $this->tableCount(Tables::LEDGER), 'A refused call created nothing.');
    }

    public function testInTheEngineTheLadderStaysInTheDatabaseWhateverTheThrottleAllows(): void
    {
        $service = $this->build(throttle: $this->throttle(perWindow: 100));

        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email()));
        $service->invalidateAllFor($this->actor(), $this->email());

        $again = $service->startFlow($this->actor(), $this->email());

        self::assertInstanceOf(CooldownActiveDTO::class, $again, 'A permissive Redis throttle does not disable the cooldown ladder.');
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

        self::assertSame(ErasureStatusEnum::Erased, $report->throttle);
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
