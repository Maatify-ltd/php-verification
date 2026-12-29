<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Adapter\Redis\Client\PhpRedisScriptClient;
use Maatify\Verification\Adapter\Redis\Client\PredisScriptClient;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;
use Maatify\Verification\Contract\Conformance\IssuanceThrottleConformance;
use Maatify\Verification\Contract\Conformance\ReadCacheConformance;
use Maatify\Verification\Tests\Support\Raised;
use Maatify\Verification\Tests\Support\Redis\Endpoint;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Retry\Retry;
use Predis\Retry\Strategy\NoBackoff;
use Throwable;
use TypeError;

/**
 * The two shipped client bridges on their REAL client libraries (design 3.2 ب, plan 4أ items 1, 8, 12): reply
 * normalization, failure mapping, what is refused at construction, that an ambiguous failure never re-runs a script,
 * and the shared conformance suites. The bridge claims nothing the real client was not seen to do.
 */
final class RedisClientBridgesTest extends TestCase
{
    private RespClient $redis;

    protected function setUp(): void
    {
        $this->redis = Endpoint::resp();
        $this->redis->flushAll();
    }

    private function prefix(): string
    {
        return 'it:' . bin2hex(random_bytes(6)) . ':';
    }

    public function testEveryClientConformsToTheCacheAndThrottleSuites(): void
    {
        foreach (Endpoint::clients() as $name => $client) {
            self::assertSame(
                [],
                ReadCacheConformance::failures(
                    fn(): VerificationReadCacheInterface => Fixtures::cache($client, $this->prefix()),
                    static function (int $seconds): void {
                        sleep($seconds);
                    },
                ),
                $name . ': cache',
            );
            self::assertSame(
                [],
                IssuanceThrottleConformance::failures(
                    fn(array $limits) => Fixtures::throttle($client, $this->prefix(), Fixtures::registry($limits)),
                    static function (int $seconds): void {
                        sleep($seconds);
                    },
                ),
                $name . ': throttle',
            );
        }
    }

    /**
     * A script that changes state must run exactly once per call on the success path. The shipped scripts are idempotent
     * for equal arguments, so only a probe that counts can tell one run from two: an INCR returns 1 after one run and
     * 2 if the bridge ran the script twice.
     */
    public function testEveryClientRunsAStateChangingScriptExactlyOncePerCall(): void
    {
        foreach (Endpoint::clients() as $name => $client) {
            $key = 'once:' . $name . ':' . bin2hex(random_bytes(4));

            self::assertSame(1, $client->eval('return redis.call("INCR", KEYS[1])', [$key], []), $name . ': the first call ran the script once');
            self::assertSame(2, $client->eval('return redis.call("INCR", KEYS[1])', [$key], []), $name . ': the second call ran it once more, not twice');
            self::assertSame('2', $this->redis->command('GET', $key), $name . ': the stored count is the number of calls');
        }
    }

    public function testEveryClientNormalizesRepliesTheSameWay(): void
    {
        foreach (Endpoint::clients() as $name => $client) {
            self::assertNull($client->eval('return false', [], []), $name . ': nil is null');
            self::assertSame(7, $client->eval('return 7', [], []), $name . ': an integer is an int');
            self::assertSame('x', $client->eval('return ARGV[1]', [], ['x']), $name . ': a string is a string');
            self::assertSame('5', $client->eval('return ARGV[1]', [], [5]), $name . ': an int argument is sent as text');
            self::assertSame([1, 'a', null], $client->eval('return {1, "a", false}', [], []), $name . ': a list keeps the same rules, nil inside is null');
            self::assertSame('k1', $client->eval('return KEYS[1]', ['k1'], []), $name . ': keys reach KEYS');
        }
    }

    public function testAStatusReplyIsNotASupportedShapeOnTheRealClients(): void
    {
        // The scripts never return a status. phpredis turns one into `true`, which the bridge refuses as an unsupported
        // shape; Predis turns it into a string. Neither can become the integer `1` the adapters accept as success.
        $phpredis = Raised::by(static fn() => (new PhpRedisScriptClient(Endpoint::phpRedis()))->eval('return redis.status_reply("ok")', [], []));
        self::assertNotNull($phpredis, 'phpredis hands a status back as `true`, which is not a supported shape: the bridge raises.');
        self::assertNotInstanceOf(\Error::class, $phpredis);

        $predis = (new PredisScriptClient(Endpoint::predis()))->eval('return redis.status_reply("ok")', [], []);
        self::assertSame('ok', $predis, 'Predis hands a status back as a string, so it can never be an integer success.');
    }

    public function testEveryClientRaisesForAServerErrorAndKeepsWorkingAfterwards(): void
    {
        foreach (Endpoint::clients() as $name => $client) {
            foreach (['return redis.call("BOGUS")', 'return redis.error_reply("MY custom")', 'error("lua failure")', 'return redis.call("LPUSH", KEYS[1], 1)'] as $script) {
                $this->redis->command('SET', 'wrongtype', 'x');
                $keys = str_contains($script, 'LPUSH') ? ['wrongtype'] : [];

                $exception = Raised::by(static fn() => $client->eval($script, $keys, []));

                self::assertNotNull($exception, $name . ' did not raise for: ' . $script);
                self::assertNotInstanceOf(\Error::class, $exception, $name . ': a server error is an exception, not a PHP error');
                self::assertStringNotContainsString('wrongtype', $exception->getMessage(), $name . ': the message does not carry keys');
            }

            self::assertSame(1, $client->eval('return 1', [], []), $name . ' works after errors');
        }
    }

    public function testAnUnreachableServerRaisesOnEveryClient(): void
    {
        $dead = [
            // A closed phpredis client quietly reconnects to a live server, so "dead" means the peer went away: a
            // listener that accepts the connection and then disappears.
            'phpredis' => static function (): ScriptClientInterface {
                $server = stream_socket_server('tcp://127.0.0.1:0');
                self::assertNotFalse($server);
                $name = (string) stream_socket_get_name($server, false);
                $redis = new \Redis();
                $redis->connect('127.0.0.1', (int) substr($name, (int) strrpos($name, ':') + 1), 1.0, null, 0, 1.0);
                $redis->setOption(\Redis::OPT_READ_TIMEOUT, 0.5);
                $bridge = new PhpRedisScriptClient($redis);
                $accepted = stream_socket_accept($server, 1);
                self::assertNotFalse($accepted);
                fclose($accepted);
                fclose($server);

                return $bridge;
            },
            'predis' => static fn(): ScriptClientInterface => new PredisScriptClient(new Client(['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.2, 'read_write_timeout' => 0.2])),
        ];

        foreach ($dead as $name => $make) {
            $this->expectOrFail($make(), $name);
        }
    }

    private function expectOrFail(ScriptClientInterface $client, string $name): void
    {
        $exception = Raised::by(static fn() => $client->eval('return 1', [], []));

        self::assertNotNull($exception, $name . ' answered although the server is unreachable.');
        self::assertNotInstanceOf(\Error::class, $exception, $name);
    }

    // ----- what is refused at construction (and what is documented instead) ------------------------------

    public function testThePhpRedisBridgeRefusesWhatTheClientReportsAsUnsafe(): void
    {
        self::assertInstanceOf(PhpRedisScriptClient::class, new PhpRedisScriptClient(Endpoint::phpRedis()));

        $prefixed = Endpoint::phpRedis();
        $prefixed->setOption(\Redis::OPT_PREFIX, 'x:');
        $serialized = Endpoint::phpRedis();
        $serialized->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
        $compressed = null;

        foreach (['COMPRESSION_LZF', 'COMPRESSION_ZSTD', 'COMPRESSION_LZ4'] as $constant) {
            if (defined('\\Redis::' . $constant)) {
                $compressed = Endpoint::phpRedis();
                $compressed->setOption(\Redis::OPT_COMPRESSION, (int) constant('\\Redis::' . $constant));

                break;
            }
        }
        $noRead = Endpoint::phpRedis(2.0, 0.0);
        $noConnect = Endpoint::phpRedis(0.0, 2.0);
        $closed = Endpoint::phpRedis();
        $closed->close();

        $manyRetries = Endpoint::phpRedis();
        $manyRetries->setOption(\Redis::OPT_MAX_RETRIES, PhpRedisScriptClient::MAX_RETRIES + 1);
        $unsafe = ['retries beyond the tested range' => $manyRetries, 'prefix' => $prefixed, 'serializer' => $serialized, 'read timeout' => $noRead, 'connect timeout' => $noConnect, 'not connected' => $closed];

        if ($compressed !== null) {
            $unsafe['compression'] = $compressed; // Only when this build of ext-redis has a compression algorithm.
        }

        foreach ($unsafe as $what => $client) {
            self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => new PhpRedisScriptClient($client)), 'The bridge must refuse a client with: ' . $what);
        }
    }

    public function testThePredisBridgeRefusesWhatTheClientReportsAsUnsafe(): void
    {
        self::assertInstanceOf(PredisScriptClient::class, new PredisScriptClient(Endpoint::predis()));

        $node = ['host' => Endpoint::host(), 'port' => Endpoint::port()];
        $bounded = $node + ['timeout' => 2.0, 'read_write_timeout' => 2.0];
        self::assertInstanceOf(PredisScriptClient::class, new PredisScriptClient(new Client($bounded + ['retry' => new Retry(new NoBackoff(), 0)])));

        $unsafe = [
            'prefix' => new Client($node + ['timeout' => 2.0], ['prefix' => 'x:']),
            'connect timeout' => new Client($node + ['timeout' => 0.0, 'read_write_timeout' => 2.0]),
            'no connect timeout set' => new Client($node + ['read_write_timeout' => 2.0]),
            'no read timeout set' => new Client($node + ['timeout' => 2.0]),
            'a non-numeric read timeout' => new Client($node + ['timeout' => 2.0, 'read_write_timeout' => 'soon']),
            'an infinite read timeout' => new Client($node + ['timeout' => 2.0, 'read_write_timeout' => INF]),
            'a negative read timeout' => new Client($node + ['timeout' => 2.0, 'read_write_timeout' => -1]),
            'a zero read timeout' => new Client($node + ['timeout' => 2.0, 'read_write_timeout' => 0]),
            'one automatic retry' => new Client($bounded + ['retry' => new Retry(new NoBackoff(), 1)]),
            'unlimited automatic retries' => new Client($bounded + ['retry' => new Retry(new NoBackoff(), -1)]),
            'a retry setting that is not a Retry' => new Client($bounded + ['retry' => 3]),
            'cluster' => new Client([$node], ['cluster' => 'redis']),
            'replication' => new Client([$node], ['replication' => 'predis']),
        ];

        foreach ($unsafe as $what => $client) {
            self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => new PredisScriptClient($client)), 'The bridge must refuse a client with: ' . $what);
        }
    }

    public function testABridgeNeedsTheRealClientObject(): void
    {
        foreach ([PhpRedisScriptClient::class, PredisScriptClient::class] as $class) {
            self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => (new \ReflectionClass($class))->newInstance(new \stdClass())), $class . ' must demand its client object.');
        }
    }

    // ----- an ambiguous failure never re-runs a state-changing script -------------------------------------

    /** The child's stdout pipe (the process API's by-reference array is typed differently by version). */
    private static function stdout(mixed $pipes): mixed
    {
        return is_array($pipes) ? ($pipes[1] ?? null) : null;
    }

    /** @return array{resource, int, resource} */
    private function startProxy(): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/redis-fault-proxy.php', Endpoint::host(), (string) Endpoint::port()], $descriptors, $pipes);
        self::assertIsResource($process);
        $out = self::stdout($pipes);
        self::assertIsResource($out);
        stream_set_blocking($out, false);
        $port = '';

        for ($waited = 0; $port === '' && $waited < 3000; ++$waited) {
            $port = trim((string) fgets($out));

            if ($port === '') {
                usleep(1000);
            }
        }

        self::assertNotSame('', $port, 'The fault proxy did not start.');

        return [$process, (int) $port, $out];
    }

    /** @param resource $process */
    private function stopProxy($process): void
    {
        proc_terminate($process);
        proc_close($process);
    }

    public function testAScriptThatRanButWhoseReplyWasLostIsNeverRunAgainByTheRealClients(): void
    {
        foreach (['phpredis' => 10, 'phpredis, no retries' => 0, 'phpredis, one retry' => 1, 'phpredis, the tested maximum' => PhpRedisScriptClient::MAX_RETRIES, 'predis' => null, 'predis, no retries' => 0] as $name => $retries) {
            [$process, $port] = $this->startProxy();

            try {
                $this->redis->command('DEL', 'ambiguous');

                if (str_starts_with($name, 'phpredis')) {
                    $redis = new \Redis();
                    $redis->connect('127.0.0.1', $port, 2.0, null, 0, 2.0);
                    $redis->setOption(\Redis::OPT_MAX_RETRIES, $retries);
                    $client = new PhpRedisScriptClient($redis);
                } else {
                    $parameters = ['host' => '127.0.0.1', 'port' => $port, 'timeout' => 2.0, 'read_write_timeout' => 2.0];
                    $client = new PredisScriptClient(new Client($retries === null ? $parameters : $parameters + ['retry' => new Retry(new NoBackoff(), $retries)]));
                }

                $exception = Raised::by(static fn() => $client->eval('return redis.call("INCR", KEYS[1])', ['ambiguous'], []));

                self::assertNotNull($exception, $name . ': the lost reply must be a failure.');
                self::assertNotInstanceOf(\Error::class, $exception);

                self::assertSame('1', $this->redis->command('GET', 'ambiguous'), $name . ': the script ran exactly once and the client did not run it again.');
            } finally {
                $this->stopProxy($process);
            }
        }
    }

    public function testAnAmbiguousThrottleCallStaysConsumedAndFailsClosedWithoutAReplay(): void
    {
        [$process, $port] = $this->startProxy();

        try {
            $redis = new \Redis();
            $redis->connect('127.0.0.1', $port, 2.0, null, 0, 2.0);
            $prefix = $this->prefix();
            $throttle = Fixtures::throttle(new PhpRedisScriptClient($redis), $prefix);

            self::assertInstanceOf(
                VerificationInfrastructureException::class,
                Raised::by(static fn() => $throttle->assertAllowed(new ActorType('customer'), '42', new VerificationPurpose('email_verification'))),
                'An ambiguous failure fails closed.',
            );

            $key = (new \Maatify\Verification\ValueObject\ActorKey(new ActorType('customer'), '42'))->canonical();
            self::assertSame(1, $this->redis->command('ZCARD', $prefix . 't:' . $key . ':email_verification'), 'The consumption that may have happened stays counted, once: it is not refunded and not replayed.');
        } finally {
            $this->stopProxy($process);
        }
    }
}
