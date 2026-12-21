<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Integration\Engine\EngineTestCase;
use Maatify\Verification\Tests\Support\Raised;
use Maatify\Verification\Tests\Support\Redis\Endpoint;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;

/**
 * A real outage, a recovery and a clean restart of the disposable Redis in the middle of one session (plan 4A items
 * 4 and 5), with the SAME service and the SAME client objects throughout: the orchestration's control script stops
 * the container (the server is genuinely unreachable), starts it on the same endpoint, and restarts it. A flush is a
 * different event (memory emptied, server up) and is covered in {@see RedisLayerEngineTest}.
 */
final class RedisLayerOutageTest extends EngineTestCase
{
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        Endpoint::resp()->flushAll();
        $this->prefix = 'out:' . bin2hex(random_bytes(6)) . ':';
    }

    protected function tearDown(): void
    {
        $this->control('start');
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function clients(): iterable
    {
        yield 'resp' => ['resp'];
        yield 'phpredis' => ['phpredis'];
        yield 'predis' => ['predis'];
    }

    private function control(string $action): void
    {
        $script = getenv('VERIFICATION_INTEGRATION_REDIS_CTL');
        self::assertIsString($script, 'The orchestration provides the Redis control script.');
        self::assertNotSame('', $script);
        exec(escapeshellarg($script) . ' ' . escapeshellarg($action) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, 'redis ' . $action . ': ' . implode("\n", $output));

        if ($action !== 'stop') {
            self::assertSame('PONG', Endpoint::resp()->command('PING'), 'The server is back on the same endpoint and proves itself.');
        }
    }

    private function ledgerRows(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM `' . Tables::LEDGER . '`');
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    /**
     * @phpstan-impure
     *
     * @return int Redis entries of the read cache right now.
     */
    private function cacheEntries(): int
    {
        $keys = Endpoint::resp()->command('KEYS', $this->prefix . 'c:e:*');

        return is_array($keys) ? count($keys) : 0;
    }

    /** Runs `$call` until it stops raising: a client may need one command to notice the server is back. */
    private function eventually(\Closure $call): mixed
    {
        $last = new \LogicException('no attempt ran');

        for ($attempt = 0; $attempt < 6; ++$attempt) {
            try {
                return $call();
            } catch (\Throwable $exception) {
                $last = $exception;
                usleep(300_000);
            }
        }

        throw $last;
    }

    #[DataProvider('clients')]
    public function testWorkingThenARealOutageThenRecoveryThenACleanRestartWithTheSameServiceAndClient(string $kind): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $operation = $context['operation'] ?? '';
                    $this->warnings[] = (is_string($operation) ? $operation : '') . ' ' . (string) $message;
                }
            }
        };
        // The consumer owns the connection. phpredis, once a command found the server gone, stays disconnected until
        // its owner connects again (measured: it does not reconnect by itself); Predis and the RESP client reconnect.
        $redis = null;

        if ($kind === 'phpredis') {
            $redis = Endpoint::phpRedis();
            $client = new \Maatify\Verification\Adapter\Redis\Client\PhpRedisScriptClient($redis);
        } else {
            $client = Endpoint::clients()[$kind];
        }

        $reconnect = static function () use ($redis): void {
            $redis?->connect(Endpoint::host(), Endpoint::port(), 2.0, null, 0, 2.0);
        };
        $service = $this->build(
            throttle: Fixtures::throttle($client, $this->prefix . 't:'),
            cache: Fixtures::cache($client, $this->prefix . 'c:'),
            logger: $logger,
        );
        $first = $this->actor('701');
        $second = $this->actor('702');

        // 1. working
        self::assertInstanceOf(StartedDTO::class, $service->startFlow($first, $this->email()));
        $fresh = $service->inspect($first, $this->email(), ReadConsistencyEnum::Fresh);
        self::assertEquals($fresh, $service->inspect($first, $this->email(), ReadConsistencyEnum::Cached));
        self::assertGreaterThan(0, $this->cacheEntries(), 'The view is in Redis.');
        self::assertSame([], $logger->warnings, 'Nothing failed while Redis was up.');

        // 2. a real outage in the middle of the session
        $this->control('stop');
        $rows = $this->ledgerRows();

        self::assertInstanceOf(VerificationInfrastructureException::class, Raised::by(fn() => $service->startFlow($second, $this->email())), 'The throttle fails closed during the outage.');
        self::assertSame($rows, $this->ledgerRows(), 'It failed before the transaction: nothing was written for the refused start.');
        self::assertEquals($fresh, $service->inspect($first, $this->email(), ReadConsistencyEnum::Cached), 'The cache is down: the database answers the same view.');
        self::assertNotSame([], $logger->warnings, 'The cache failure was logged.');

        // 3. recovery, same objects: the entry is gone with the memory, the database answers, and the cache refills
        $this->control('start');
        self::assertSame(0, $this->cacheEntries(), 'Redis came back empty: nothing is persisted, by design.');

        if ($redis !== null) {
            $service->inspect($first, $this->email(), ReadConsistencyEnum::Cached);
            self::assertFalse($redis->isConnected(), 'phpredis does not reconnect by itself after the server was gone: its owner must.');
            self::assertSame(0, $this->cacheEntries(), 'Until then the cache is bypassed...');
            self::assertInstanceOf(VerificationInfrastructureException::class, Raised::by(fn() => $service->startFlow($second, $this->email())), '...and the throttle keeps failing closed.');
            $reconnect();
        }


        // A cache failure is swallowed, so a read never raises: poll until the same client has reconnected and refilled.
        for ($attempt = 0; $attempt < 10 && $this->cacheEntries() === 0; ++$attempt) {
            self::assertEquals($fresh, $service->inspect($first, $this->email(), ReadConsistencyEnum::Cached), 'Every read is answered from the database, refilled or not.');
            usleep(300_000);
        }

        self::assertGreaterThan(0, $this->cacheEntries(), 'The same client reconnected and the cache refilled.');
        self::assertInstanceOf(StartedDTO::class, $this->eventually(fn() => $service->startFlow($second, $this->email())), 'The throttle admits again.');

        // 4. a separate, clean restart: throttle counts are forgotten, the ladder in the database is not
        $throttle = Fixtures::throttle($client, $this->prefix . 'u:');
        $third = $this->actor('703');
        $consume = fn() => $throttle->assertAllowed($third->type, $third->id, $this->email());

        for ($i = 0; $i < 3; ++$i) {
            $this->eventually($consume);
        }

        self::assertInstanceOf(VerificationRateLimitedException::class, Raised::by($consume), 'The fourth call in the window is refused.');
        $this->control('restart');
        $reconnect();
        self::assertNull($this->eventually($consume), 'After a restart the counts are gone: the call is admitted (the documented weakness of volatile memory).');
        $again = $this->eventually(fn() => $service->startFlow($second, $this->email()));
        self::assertInstanceOf(CooldownActiveDTO::class, $again, 'The cooldown ladder lives in the database and survived the restart.');
    }

    public function testTheMarkerIsWrittenAgainAfterARestartSoTheGuardStillProvesTheInstance(): void
    {
        $this->control('restart');

        self::assertSame('PONG', RespClient::fromEnvironment()->command('PING'));
    }
}
