<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Redis;

use LogicException;
use Maatify\Verification\Contract\ReadToken;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Redis\ScriptClientInterface;
use Maatify\Verification\Result\FlowView;
use Maatify\Verification\Tests\Support\Raised;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\ScriptedClient;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;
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

    // ----- cache: get -------------------------------------------------------------------------------------

    public function testGetTreatsNilAsAnOrdinaryMissAndAnUndecodablePayloadAsAFailure(): void
    {
        self::assertNull(Fixtures::cache(new ScriptedClient([null]), 'p:')->get(self::actor(), self::purpose()), 'nil is a miss, not an error');
        self::assertInstanceOf(FlowView::class, Fixtures::cache(new ScriptedClient([self::view()]), 'p:')->get(self::actor(), self::purpose()));

        foreach (['not json', '[]', '{"l":"x"}', '{"g":"x","l":[[1,"bad-date",3]]}', '{"g":"x","l":[["a","2026-01-01T00:00:00.000000",3]]}', '{"g":"x","l":[],"n":"bad"}', 7, ['x']] as $reply) {
            $this->expectOrFail(static fn() => Fixtures::cache(new ScriptedClient([$reply]), 'p:')->get(self::actor(), self::purpose()));
        }
    }

    // ----- cache: put -------------------------------------------------------------------------------------

    public function testPutDistinguishesTheLegalRefusalFromAFailure(): void
    {
        $token = new ReadToken(self::actor(), 'gen');
        $view = new FlowView([], false, null);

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

    public function testATransportFailureBecomesAnInfrastructureFailureAndIsNeverRetried(): void
    {
        $down = new ScriptedClient([new RuntimeException('connection lost: secret-host:6379'), new RuntimeException('again')]);
        $cache = Fixtures::cache($down, 'p:');
        $throttle = Fixtures::throttle($down, 'p:');

        try {
            $cache->beginRead(self::actor());
            self::fail('A transport failure is a failure.');
        } catch (VerificationInfrastructureException $exception) {
            self::assertStringNotContainsString('secret-host', $exception->getMessage(), 'The message is generic; the cause stays in `previous`.');
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
        }

        $this->expectOrFail(static fn() => $throttle->assertAllowed(new ActorType('customer'), '42', self::purpose()));
        self::assertCount(2, $down->calls, 'One call per operation: nothing is replayed after a failure.');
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
            self::assertInstanceOf(LogicException::class, Raised::by(static fn() => Fixtures::cache($client, 'p:', $history)), $name . ' must be refused by the cache.');
            self::assertInstanceOf(LogicException::class, Raised::by(static fn() => Fixtures::throttle($client, 'p:', null, $history)), $name . ' must be refused by the throttle.');
        }

        $ok = ['complete' => true, 'retired' => [['prefix' => 'old:', 'purposes' => ['email_verification'], 'maxTtlSeconds' => 86400]]];
        Fixtures::cache($client, 'p:', $ok);
        Fixtures::throttle($client, 'p:', null, $ok);
        $this->expectException(LogicException::class);
        Fixtures::cache($client, '');
    }

    public function testTheHistoryHasNoDefault(): void
    {
        foreach (['Maatify\Verification\Redis\RedisReadCache', 'Maatify\Verification\Redis\RedisIssuanceThrottle'] as $class) {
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
}
