<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Redis;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\Tests\Support\Raised;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\ScriptedClient;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The pinned reply table of the Redis layer (design 3.2 ج): what each script may answer, what is an ordinary miss
 * or a legal refusal, and what must become a failure. No Redis is involved: the adapter is fed every reply,
 * including the ones a real server never sends, so an unexpected shape can never become a silent success.
 */
final class RedisReplyContractTest extends TestCase
{
    private static function actor(): ActorKey
    {
        return new ActorKey(new ActorType('customer'), '42');
    }

    private static function purpose(): VerificationPurpose
    {
        return new VerificationPurpose('email_verification');
    }

    private static function view(): string
    {
        return '{"g":"gen","l":[],"x":false,"n":null}';
    }

    // ----- cache: beginRead -------------------------------------------------------------------------------

    public function testBeginReadAcceptsOnlyANonEmptyString(): void
    {
        self::assertSame('g1', Fixtures::cache(new ScriptedClient(['g1']), 'p:')->beginRead(self::actor())->generation);

        foreach ([null, '', 1, ['g']] as $reply) {
            $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([$reply]), 'p:')->beginRead(self::actor()));
        }
    }

    // ----- cache: a payload is accepted only if it is exactly what the adapter writes ---------------------

    /** @return iterable<string, array{string}> */
    public static function corruptPayloads(): iterable
    {
        yield 'not json' => ['{'];
        yield 'a scalar' => ['7'];
        yield 'missing generation' => ['{"l":[],"x":false,"n":null}'];
        yield 'numeric generation' => ['{"g":5,"l":[],"x":false,"n":null}'];
        yield 'empty generation' => ['{"g":"","l":[],"x":false,"n":null}'];
        yield 'missing exhausted flag' => ['{"g":"gen","l":[],"n":null}'];
        yield 'exhausted is not a bool' => ['{"g":"gen","l":[],"x":1,"n":null}'];
        yield 'exhausted is a string' => ['{"g":"gen","l":[],"x":"false","n":null}'];
        yield 'missing next start' => ['{"g":"gen","l":[],"x":false}'];
        yield 'next start is a number' => ['{"g":"gen","l":[],"x":false,"n":5}'];
        yield 'flows are an object' => ['{"g":"gen","l":{"a":[1,"2026-01-01T00:00:00.000000",1]},"x":false,"n":null}'];
        yield 'flows are not a list' => ['{"g":"gen","l":"none","x":false,"n":null}'];
        yield 'a row of two' => ['{"g":"gen","l":[[1,"2026-01-01T00:00:00.000000"]],"x":false,"n":null}'];
        yield 'a row of four' => ['{"g":"gen","l":[[1,"2026-01-01T00:00:00.000000",1,9]],"x":false,"n":null}'];
        yield 'a row that is an object' => ['{"g":"gen","l":[{"a":1,"b":"2026-01-01T00:00:00.000000","c":1}],"x":false,"n":null}'];
        yield 'flow id is a string' => ['{"g":"gen","l":[["1","2026-01-01T00:00:00.000000",1]],"x":false,"n":null}'];
        yield 'attempts are a float' => ['{"g":"gen","l":[[1,"2026-01-01T00:00:00.000000",1.5]],"x":false,"n":null}'];
        yield 'negative attempts' => ['{"g":"gen","l":[[1,"2026-01-01T00:00:00.000000",-1]],"x":false,"n":null}'];
        yield 'an invalid calendar date a parser would normalize' => ['{"g":"gen","l":[[1,"2026-02-31T00:00:00.000000",1]],"x":false,"n":null}'];
        yield 'month thirteen' => ['{"g":"gen","l":[[1,"2026-13-01T00:00:00.000000",1]],"x":false,"n":null}'];
        yield 'hour 25' => ['{"g":"gen","l":[[1,"2026-01-01T25:00:00.000000",1]],"x":false,"n":null}'];
        yield 'a date without microseconds' => ['{"g":"gen","l":[[1,"2026-01-01T00:00:00",1]],"x":false,"n":null}'];
        yield 'an invalid next start date' => ['{"g":"gen","l":[],"x":false,"n":"2026-02-30T00:00:00.000000"}'];
        yield 'an extra key' => ['{"g":"gen","l":[],"x":false,"n":null,"z":1}'];
        yield 'keys in another order' => ['{"l":[],"g":"gen","x":false,"n":null}'];
    }

    #[DataProvider('corruptPayloads')]
    public function testAPayloadThatIsNotExactlyWhatTheAdapterWritesIsAFailureNeverAView(string $payload): void
    {
        $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([['gen', $payload]]), 'p:')->get(self::actor(), self::purpose()));
    }

    public function testAnExactPayloadRoundTrips(): void
    {
        $at = new \DateTimeImmutable('2026-03-04T05:06:07.123456', new \DateTimeZone('UTC'));
        $view = new FlowViewDTO([new \Maatify\Verification\DTO\LiveFlowDTO(new \Maatify\Verification\ValueObject\FlowId(7), $at, 2)], true, $at);
        $payload = \Maatify\Verification\Tests\Support\Redis\Inspector::payload('gen', $view);

        self::assertEquals($view, Fixtures::cache(new ScriptedClient([['gen', $payload]]), 'p:')->get(self::actor(), self::purpose()));
        self::assertNull(Fixtures::cache(new ScriptedClient([['other', $payload]]), 'p:')->get(self::actor(), self::purpose()), 'A valid entry of another generation is a miss.');
        $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([['other', str_replace('"x":true', '"x":"invalid"', $payload)]]), 'p:')->get(self::actor(), self::purpose()));
    }

    // ----- cache: get -------------------------------------------------------------------------------------

    public function testGetTreatsNilAsAnOrdinaryMissAndAnUndecodablePayloadAsAFailure(): void
    {
        self::assertNull(Fixtures::cache(new ScriptedClient([null]), 'p:')->get(self::actor(), self::purpose()), 'nil is a miss, not an error');
        self::assertInstanceOf(FlowViewDTO::class, Fixtures::cache(new ScriptedClient([['gen', self::view()]]), 'p:')->get(self::actor(), self::purpose()));

        foreach (['not json', '[]', '{"l":"x"}', '{"g":"x","l":[[1,"bad-date",3]]}', '{"g":"x","l":[["a","2026-01-01T00:00:00.000000",3]]}', '{"g":"x","l":[],"n":"bad"}'] as $payload) {
            $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([['x', $payload]]), 'p:')->get(self::actor(), self::purpose()));
        }

        foreach ([7, 'bare string', ['x'], ['x', 7], [1, 'x'], ['a', 'b', 'c']] as $reply) {
            $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([$reply]), 'p:')->get(self::actor(), self::purpose()));
        }
    }

    // ----- cache: put -------------------------------------------------------------------------------------

    public function testPutDistinguishesTheLegalRefusalFromAFailure(): void
    {
        $token = new ReadToken(self::actor(), 'gen');
        $view = new FlowViewDTO([], false, null);

        self::assertTrue(Fixtures::cache(new ScriptedClient([1]), 'p:')->put($token, self::purpose(), $view, 60));
        self::assertFalse(Fixtures::cache(new ScriptedClient([0]), 'p:')->put($token, self::purpose(), $view, 60), 'A refused compare-and-set is a normal false, not an outage.');

        foreach ([null, 2, -1, '1', ['1']] as $reply) {
            $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([$reply]), 'p:')->put($token, self::purpose(), $view, 60));
        }

        $client = new ScriptedClient();
        self::assertFalse(Fixtures::cache($client, 'p:')->put($token, self::purpose(), $view, 0));
        self::assertFalse(Fixtures::cache($client, 'p:')->put($token, self::purpose(), $view, 3601));
        self::assertSame([], $client->calls, 'A lifetime outside the bound never reaches Redis.');
    }

    // ----- destructive operations: only the exact integer 1 ----------------------------------------------

    /** @return iterable<string, array{mixed}> */
    public static function notSuccess(): iterable
    {
        yield 'zero' => [0];
        yield 'nil' => [null];
        yield 'true-like string' => ['1'];
        yield 'two' => [2];
        yield 'negative' => [-1];
        yield 'list' => [[1]];
        yield 'empty string' => [''];
    }

    #[DataProvider('notSuccess')]
    public function testInvalidateAndEraseSucceedOnlyOnTheExactIntegerOne(mixed $reply): void
    {
        /** @var int|string|list<mixed>|null $reply */
        $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([$reply]), 'p:')->invalidateActor(self::actor()));
        $this->expectOrFail(static fn() => Fixtures::throttle(new ScriptedClient([$reply]), 'p:')->eraseActor(new ActorType('customer'), '42'));
    }

    public function testInvalidateAndEraseSucceedOnOneWhenTheHistoryIsComplete(): void
    {
        $cache = new ScriptedClient([1]);
        $throttle = new ScriptedClient([1]);

        Fixtures::cache($cache, 'p:')->invalidateActor(self::actor());
        Fixtures::throttle($throttle, 'p:')->eraseActor(new ActorType('customer'), '42');

        self::assertCount(1, $cache->calls, 'The erasure ran once and was accepted.');
        self::assertCount(1, $throttle->calls);
    }

    public function testAnIncompleteHistoryNeverReportsSuccessEvenWhenTheScriptSaysOne(): void
    {
        $incomplete = ['complete' => false, 'retired' => []];
        $client = new ScriptedClient([1, 1]);

        $this->expectOrFail(static fn() => Fixtures::cache($client, 'p:', $incomplete)->invalidateActor(self::actor()));
        $this->expectOrFail(static fn() => Fixtures::throttle($client, 'p:', null, $incomplete)->eraseActor(new ActorType('customer'), '42'));
        self::assertCount(2, $client->calls, 'It still deletes what it can before it reports the failure.');
    }

    // ----- throttle: assertAllowed -----------------------------------------------------------------------

    public function testTheThrottleAllowsOnlyOnZeroAndRefusesOnAPositiveWait(): void
    {
        Fixtures::throttle(new ScriptedClient([0]), 'p:')->assertAllowed(new ActorType('customer'), '42', self::purpose());

        try {
            Fixtures::throttle(new ScriptedClient([1500]), 'p:')->assertAllowed(new ActorType('customer'), '42', self::purpose());
            self::fail('A positive reply is a refusal.');
        } catch (VerificationRateLimitedException $exception) {
            self::assertSame(2, $exception->retryAfterSeconds);
        }

        foreach ([null, -1, -500, '0', '5', [0], ''] as $reply) {
            $this->expectOrFail(static fn() => Fixtures::throttle(new ScriptedClient([$reply]), 'p:')->assertAllowed(new ActorType('customer'), '42', self::purpose()));
        }
    }

    // ----- transport failures and ambiguity --------------------------------------------------------------

    public function testAClientsInfrastructureFailureReachesTheCallerAsItIsAndIsNeverRetried(): void
    {
        $cause = new RuntimeException('connection lost: secret-host:6379');
        $failure = VerificationInfrastructureException::permanent('The Redis command failed.', $cause);
        $down = new ScriptedClient([$failure, $failure]);
        $cache = Fixtures::cache($down, 'p:');
        $throttle = Fixtures::throttle($down, 'p:');

        try {
            $cache->beginRead(self::actor());
            self::fail('A transport failure is a failure.');
        } catch (VerificationInfrastructureException $exception) {
            self::assertSame($failure, $exception, 'The adapter adds nothing and hides nothing.');
            self::assertFalse($exception->isRetryable(), 'Nothing proves the condition is transient.');
            self::assertStringNotContainsString('secret-host', $exception->getMessage(), 'The message is generic; the cause stays in `previous`.');
            self::assertSame($cause, $exception->getPrevious());
        }

        $this->expectOrFail(static fn() => $throttle->assertAllowed(new ActorType('customer'), '42', self::purpose()));
        self::assertCount(2, $down->calls, 'One call per operation: nothing is replayed after a failure.');
    }

    /**
     * D2: the adapters convert nothing blindly. A throwable that is not the bridge's own infrastructure failure (a
     * client that breaks its contract, a defect) is not an outage and is not reported as one.
     */
    public function testAThrowableThatIsNotAnInfrastructureFailureReachesTheCallerUnchanged(): void
    {
        foreach ([new RuntimeException('a foreign client failure'), new \TypeError('a defect in the client')] as $thrown) {
            $client = new ScriptedClient([$thrown, $thrown]);

            self::assertSame($thrown, Raised::by(static fn() => Fixtures::cache($client, 'p:')->beginRead(self::actor())), $thrown::class . ' through the cache');
            self::assertSame($thrown, Raised::by(static fn() => Fixtures::throttle($client, 'p:')->assertAllowed(new ActorType('customer'), '42', self::purpose())), $thrown::class . ' through the throttle');
        }
    }

    // ----- construction ----------------------------------------------------------------------------------

    public function testTheHistoryIsMandatoryAndMustBeWellFormed(): void
    {
        $client = new ScriptedClient();
        $bad = [
            'missing complete' => ['retired' => []],
            'missing retired' => ['complete' => true],
            'extra key' => ['complete' => true, 'retired' => [], 'x' => 1],
            'complete not bool' => ['complete' => 1, 'retired' => []],
            'retired not list' => ['complete' => true, 'retired' => ['a' => []]],
            'entry not array' => ['complete' => true, 'retired' => ['x']],
            'empty prefix' => ['complete' => true, 'retired' => [['prefix' => '', 'purposes' => [], 'maxTtlSeconds' => 5]]],
            'purposes not list' => ['complete' => true, 'retired' => [['prefix' => 'a:', 'purposes' => ['k' => 'v'], 'maxTtlSeconds' => 5]]],
            'empty purpose' => ['complete' => true, 'retired' => [['prefix' => 'a:', 'purposes' => [''], 'maxTtlSeconds' => 5]]],
            'ttl not positive' => ['complete' => true, 'retired' => [['prefix' => 'a:', 'purposes' => [], 'maxTtlSeconds' => 0]]],
            'ttl not int' => ['complete' => true, 'retired' => [['prefix' => 'a:', 'purposes' => [], 'maxTtlSeconds' => '5']]],
            'entry extra key' => ['complete' => true, 'retired' => [['prefix' => 'a:', 'purposes' => [], 'maxTtlSeconds' => 5, 'z' => 1]]],
        ];

        foreach ($bad as $name => $history) {
            self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::cache($client, 'p:', $history)), $name . ' must be refused by the cache.');
            self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::throttle($client, 'p:', null, $history)), $name . ' must be refused by the throttle.');
        }

        $ok = ['complete' => true, 'retired' => [['prefix' => 'old:', 'purposes' => ['email_verification'], 'maxTtlSeconds' => 86400]]];
        Fixtures::cache($client, 'p:', $ok);
        Fixtures::throttle($client, 'p:', null, $ok);
        $this->expectException(InvalidValueException::class);
        Fixtures::cache($client, '');
    }

    public function testTheHistoryHasNoDefault(): void
    {
        foreach (['Maatify\Verification\Adapter\Redis\RedisReadCache', 'Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle'] as $class) {
            $parameters = (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [];
            $history = array_values(array_filter($parameters, static fn(\ReflectionParameter $p): bool => $p->getName() === 'history'));

            self::assertCount(1, $history, $class);
            self::assertFalse($history[0]->isOptional(), $class . ': absence of a history can never be read as an empty one.');
        }
    }

    /** @param \Closure(): mixed $call */
    private function expectOrFail(\Closure $call): void
    {
        self::assertInstanceOf(VerificationInfrastructureException::class, Raised::by($call), 'The reply must not be accepted.');
    }

    public function testTheScriptClientPortIsOneMethod(): void
    {
        self::assertSame(['eval'], array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(ScriptClientInterface::class))->getMethods()));
    }

    // ----- the limits the adapter can represent exactly -------------------------------------------------------

    /**
     * @param array<mixed> $limits
     */
    private static function registryOf(array $limits): \Maatify\Verification\Config\VerificationPolicyRegistry
    {
        $windows = [];

        foreach ($limits as $window => $allowed) {
            $windows[(int) $window] = is_int($allowed) ? $allowed : 0;
        }

        return new \Maatify\Verification\Config\VerificationPolicyRegistry([\Maatify\Verification\Tests\Support\Policies::email(limits: $windows)]);
    }

    public function testTheThrottleAcceptsItsLimitsAndRefusesBeyondThemAtConstruction(): void
    {
        $max = \Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle::MAX_WINDOW_SECONDS;
        $most = \Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle::MAX_ALLOWED;
        $registry = static fn(array $limits) => self::registryOf($limits);

        self::assertNull(Raised::by(static fn() => Fixtures::throttle(new ScriptedClient([]), 'p:', $registry([$max => $most]))), 'The widest window and the largest limit are accepted.');
        self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::throttle(new ScriptedClient([]), 'p:', $registry([$max + 1 => 1]))), 'One second beyond the widest window.');
        self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::throttle(new ScriptedClient([]), 'p:', $registry([3600 => $most + 1]))), 'One beyond the largest limit.');
        self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::throttle(new ScriptedClient([]), 'p:', $registry([PHP_INT_MAX => 1]))), 'A window whose milliseconds would overflow.');
    }

    public function testTheHistoryBoundAcceptsItsLimitAndRefusesBeyondIt(): void
    {
        $max = \Maatify\Verification\Adapter\Redis\ErasureScope::MAX_BOUND_SECONDS;
        $history = static fn(int $ttl): array => ['complete' => true, 'retired' => [['prefix' => 'old:', 'purposes' => ['a'], 'maxTtlSeconds' => $ttl]]];

        self::assertNull(Raised::by(static fn() => Fixtures::cache(new ScriptedClient([]), 'p:', $history($max))));
        self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::cache(new ScriptedClient([]), 'p:', $history($max + 1))));
        self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::cache(new ScriptedClient([]), 'p:', $history(PHP_INT_MAX))));
    }

    public function testAnOmittedHistoryIsTheLanguagesArgumentCountErrorAndAMalformedOneIsAnInvalidValue(): void
    {
        $client = new ScriptedClient([]);
        $registry = Fixtures::registry();

        self::assertInstanceOf(\ArgumentCountError::class, Raised::by(static fn() => (new \ReflectionClass(\Maatify\Verification\Adapter\Redis\RedisReadCache::class))->newInstance($client, $registry, 'p:')), 'the cache');
        self::assertInstanceOf(\ArgumentCountError::class, Raised::by(static fn() => (new \ReflectionClass(\Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle::class))->newInstance($client, $registry, 'p:')), 'the throttle');
        self::assertInstanceOf(InvalidValueException::class, Raised::by(static fn() => Fixtures::cache($client, 'p:', ['complete' => 'yes', 'retired' => []])));
    }
}
