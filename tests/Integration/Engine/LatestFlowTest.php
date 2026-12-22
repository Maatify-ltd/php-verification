<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\LatestFlowDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Integration\Support\CountingPdo;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * `latestFlow` (DEC-006): the newest flow of a scope, ended or not, read from the database in one consistent
 * snapshot; whether it is live by the rules of `inspect`, and whether its own attempts ran out.
 */
final class LatestFlowTest extends RaceTestCase
{
    private const int DAY = 86400;

    private function latest(string $id = '42'): ?LatestFlowDTO
    {
        return $this->service->latestFlow($this->actor($id), $this->email());
    }

    private function latestOrFail(string $id = '42'): LatestFlowDTO
    {
        return $this->latest($id) ?? self::fail('The scope has a newest flow.');
    }

    private function failVerify(string $wrong, int $times = 1): void
    {
        for ($i = 0; $i < $times; ++$i) {
            self::assertSame(
                InvalidVerificationCodeException::class,
                $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong)),
            );
        }
    }

    private function assertFlow(LatestFlowDTO $flow, FlowId $id, int $remaining, bool $live, bool $exhausted, string $message = ''): void
    {
        self::assertSame(
            [$id->value, $remaining, $live, $exhausted],
            [$flow->flowId->value, $flow->flowAttemptsRemaining, $flow->live, $flow->exhausted],
            $message,
        );
    }

    /** @return list<array<string, mixed>> Every stored row of the three tables, to prove a read changed none. */
    private function everything(): array
    {
        return [
            ...$this->rows('SELECT * FROM `' . Tables::SCOPES . '` ORDER BY `id`'),
            ...$this->rows('SELECT * FROM `' . Tables::LEDGER . '` ORDER BY `id`'),
            ...$this->rows('SELECT `id`, `flow_id` FROM `' . Tables::CODES . '` ORDER BY `id`'),
        ];
    }

    public function testAScopeThatNeverHadAFlowIsNullAndNothingIsCreated(): void
    {
        self::assertNull($this->latest());
        self::assertSame(0, $this->countRows(Tables::SCOPES), 'Reading never creates a scope.');
    }

    public function testALiveFlowIsReportedWithItsOwnTimesAndAttemptsWhetherOrNotItHasACode(): void
    {
        $flow = $this->started();
        $open = $this->latestOrFail();

        $this->assertFlow($open, $flow, 3, live: true, exhausted: false);
        self::assertSame('2026-06-01T10:00:00+00:00', $open->startedAt->format('c'));
        self::assertSame('2026-06-01T10:10:00+00:00', $open->expiresAt->format('c'));

        $this->service->materialize($flow);

        self::assertEquals($open, $this->latestOrFail(), 'Issuing the code changes nothing the read shows.');
    }

    /** The case `inspect` cannot answer: the flow is gone from its view, and its own `exhausted` is the scope's budget. */
    public function testAFlowThatUsedAllItsAttemptsIsExhaustedWhileTheScopeBudgetIsNot(): void
    {
        $issued = $this->issued();
        $this->failVerify($this->wrong($issued->reveal()), 3);

        self::assertSame(FlowStateEnum::Exhausted, $this->stateOf($issued->flowId));
        $this->assertFlow($this->latestOrFail(), $issued->flowId, 0, live: false, exhausted: true);

        $view = $this->service->inspect($this->actor(), $this->email());
        self::assertSame([], $view->liveFlows);
        self::assertFalse($view->exhausted, 'Three failures of a budget of five.');
    }

    public function testAnExhaustedScopeBudgetIsNotAnExhaustedFlow(): void
    {
        $first = $this->issued();
        $this->failVerify($this->wrong($first->reveal()), 3);
        $this->clock->advance('+61 seconds');
        $second = $this->issued();
        $this->failVerify($this->wrong($second->reveal()), 2);

        self::assertTrue($this->service->inspect($this->actor(), $this->email())->exhausted, 'The budget of five is used up.');
        $this->assertFlow($this->latestOrFail(), $second->flowId, 1, live: true, exhausted: false);
    }

    public function testAFlowConsumedAfterWrongCodesIsNotExhausted(): void
    {
        $issued = $this->issued();
        $this->failVerify($this->wrong($issued->reveal()), 2);
        $this->service->verify($this->actor(), $this->email(), $issued->reveal());

        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
        $this->assertFlow($this->latestOrFail(), $issued->flowId, 1, live: false, exhausted: false);
    }

    public function testAnExpiredFlowIsNotLiveNorExhaustedBeforeAndAfterItsRowIsEnded(): void
    {
        $issued = $this->issued();
        $this->failVerify($this->wrong($issued->reveal()));
        $this->clock->advance('+599 seconds');
        self::assertTrue($this->latestOrFail()->live);

        $this->clock->advance('+1 second');
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId), 'Nothing has ended the row yet.');
        $this->assertFlow($this->latestOrFail(), $issued->flowId, 2, live: false, exhausted: false);

        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal()));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($issued->flowId));
        $this->assertFlow($this->latestOrFail(), $issued->flowId, 2, live: false, exhausted: false);
    }

    public function testAnInvalidatedAndAReleasedFlowAreNotLiveNorExhausted(): void
    {
        $issued = $this->issued();
        $this->failVerify($this->wrong($issued->reveal()));
        $this->service->invalidateAllFor($this->actor());
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($issued->flowId));
        $this->assertFlow($this->latestOrFail(), $issued->flowId, 2, live: false, exhausted: false);

        $released = $this->issued('43');
        self::assertTrue($this->service->releaseIssuance($released));
        $this->assertFlow($this->latestOrFail('43'), $released->flowId, 3, live: false, exhausted: false);
    }

    /** A valid reservation is live and one that ran out is not, before any operation ends its row: as in `inspect`. */
    public function testAReservationIsLiveUntilItEndsAndIsNeverRevealed(): void
    {
        $issued = $this->issued();
        $before = $this->latestOrFail();
        $this->service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($issued->flowId));

        self::assertEquals($before, $this->latestOrFail(), 'A reserved flow looks like any live flow.');

        $this->clock->advance('+29 seconds');
        self::assertTrue($this->latestOrFail()->live);

        $this->clock->advance('+1 second');
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($issued->flowId), 'Nothing has ended the reservation yet.');
        $this->assertFlow($this->latestOrFail(), $issued->flowId, 3, live: false, exhausted: false);
        self::assertSame([], $this->service->inspect($this->actor(), $this->email())->liveFlows, 'The same rule as inspect.');
    }

    public function testAFinalizedReservationIsNotLiveNorExhausted(): void
    {
        $issued = $this->issued();
        $reservation = $this->service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertNotNull($reservation);
        $this->pdo->beginTransaction();
        $this->service->finalizeConsumption($reservation);
        $this->pdo->commit();

        $this->assertFlow($this->latestOrFail(), $issued->flowId, 3, live: false, exhausted: false);
    }

    public function testANewerFlowReplacesTheOneReportedAndScopesDoNotMix(): void
    {
        $first = $this->issued();
        $other = $this->started('43');
        $this->failVerify($this->wrong($first->reveal()), 2);
        $this->clock->advance('+60 seconds');
        $second = $this->started();

        $this->assertFlow($this->latestOrFail(), $second, 3, live: true, exhausted: false);
        self::assertSame('2026-06-01T10:01:00+00:00', $this->latestOrFail()->startedAt->format('c'));
        $this->assertFlow($this->latestOrFail('43'), $other, 3, live: true, exhausted: false);
        self::assertNull($this->service->latestFlow($this->actor(), $this->reset()), 'Another purpose is another scope.');
    }

    /** The purge may delete the newest flow and keep an older one another transaction holds: the older is never shown as the newest. */
    public function testAfterThePurgeDeletesTheNewestFlowAnOlderRetainedOneIsNotReported(): void
    {
        $older = $this->started();
        $this->clock->advance('+60 seconds');
        $newest = $this->started();
        $this->service->invalidateAllFor($this->actor());
        $this->clock->advance('+2 days');
        $holder = $this->holdFlowLock($older->value);

        VerificationFactory::purgeFromPdo(
            $this->pdo,
            new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
            $this->clock,
        )->run(self::DAY);
        $holder->rollBack();

        self::assertSame(
            [$older->value],
            array_map(fn(array $row): int => $this->intCol($row, 'id'), $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '`')),
            'The witness: the older row is there, the newest is gone.',
        );
        self::assertNotSame($older->value, $newest->value);
        self::assertNull($this->latest());

        $next = $this->started();
        self::assertSame($next->value, $this->latestOrFail()->flowId->value, 'The next flow is reported again.');
    }

    public function testAfterErasureThereIsNoLatestFlow(): void
    {
        $this->issued();
        $this->service->eraseActor($this->actor());

        self::assertNull($this->latest());
    }

    public function testTheReadChangesNoRowAndCostsNoAttempt(): void
    {
        $issued = $this->issued();
        $this->failVerify($this->wrong($issued->reveal()));
        $before = $this->everything();

        for ($i = 0; $i < 5; ++$i) {
            $this->assertFlow($this->latestOrFail(), $issued->flowId, 2, live: true, exhausted: false);
        }

        $this->clock->advance('+1 hour');
        $this->latestOrFail();

        self::assertSame($before, $this->everything());
    }

    public function testAnUnregisteredPolicyFailsClosed(): void
    {
        self::assertSame(
            PolicyNotRegisteredException::class,
            $this->thrown(fn() => $this->service->latestFlow($this->actor(), new VerificationPurpose('nope'))),
        );
    }

    /** One statement is one snapshot, with a code, without one, for an ended flow and for no flow at all. */
    public function testEveryReadIsExactlyOneStatement(): void
    {
        $counting = IntegrationDatabase::connect(CountingPdo::class);
        self::assertInstanceOf(CountingPdo::class, $counting);
        $service = $this->build(pdo: $counting);
        $this->started('open');
        $this->issued('active');
        $this->issued('ended');
        $this->service->invalidateAllFor($this->actor('ended'));

        foreach (['open', 'active', 'ended', 'none'] as $who) {
            $before = $counting->statements;
            $service->latestFlow($this->actor($who), $this->email());
            self::assertSame(1, $counting->statements - $before, $who);
        }
    }

    /**
     * Replacement on a real second connection, step by step. Superseding the old flow and starting the new one are one
     * commit, so every snapshot has a live newest flow. The witness shows what a read in two statements would return
     * when the commit falls between them: the old flow, already superseded, which was never the newest in that state.
     */
    public function testAReplacementOnAnotherConnectionIsSeenWholeOrNotAtAll(): void
    {
        $old = $this->started();
        $this->clock->advance('+60 seconds');
        $second = IntegrationDatabase::connect();
        $replacer = $this->build(pdo: $second);
        $pointer = $this->intCol($this->scopeRow(), 'latest_flow_id');

        $second->beginTransaction();
        $outcome = $replacer->startFlow($this->actor(), $this->email(), ownership: TransactionOwnershipEnum::Consumer);
        self::assertInstanceOf(StartedDTO::class, $outcome);

        $this->assertFlow($this->latestOrFail(), $old, 3, live: true, exhausted: false, message: 'Uncommitted: the old flow, whole and without waiting.');

        $second->commit();

        $this->assertFlow($this->latestOrFail(), $outcome->flowId, 3, live: true, exhausted: false, message: 'Committed: the new flow, whole.');
        self::assertSame(FlowStateEnum::Superseded, $this->stateOf($pointer), 'The witness: a second statement would mix the two.');
    }

    /** The same under load: another process replaces the flow again and again while this one reads. */
    public function testReadsRacingRepeatedReplacementsNeverMixTwoFlows(): void
    {
        $this->started();
        $gate = $this->openGate();
        $seen = [];

        try {
            $running = $this->spawn(['op' => 'replace_loop', 'actor' => '42', 'clock' => self::CLOCK, 'gate' => $gate, 'times' => 200]);
            $this->release($gate, 1);
            $deadline = microtime(true) + 60;

            do {
                $flow = $this->latestOrFail();
                self::assertTrue($flow->live, 'Every committed state has a live newest flow; a mixed read shows a superseded one.');
                $seen[$flow->flowId->value] = $flow;
                self::assertLessThan($deadline, microtime(true), 'The replacing process did not finish in time.');
            } while (proc_get_status($running['process'])['running']);

            $verdict = json_decode((string) stream_get_contents($running['stdout']), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['result' => 'replaced', 'count' => 200], $verdict, (string) stream_get_contents($running['stderr']));
        } finally {
            $this->closeGate($gate);
        }

        self::assertGreaterThan(5, count($seen), 'The reads really overlapped the replacements.');
        self::assertSame(array_keys($seen), (static function (array $ids): array {
            sort($ids);

            return $ids;
        })(array_keys($seen)), 'The newest flow never goes back to an older one.');

        foreach ($seen as $id => $flow) {
            $row = $this->flowRow($id);
            self::assertSame($this->strCol($row, 'created_at'), $flow->startedAt->format('Y-m-d H:i:s.u'));
            self::assertSame($this->strCol($row, 'expires_at'), $flow->expiresAt->format('Y-m-d H:i:s.u'));
            self::assertSame(3, $flow->flowAttemptsRemaining);
        }
    }

    /** Inside the consumer's transaction the read sees that transaction, so a flow it rolls back was never the newest. */
    public function testInsideTheConsumersTransactionItSeesThatTransactionAndFollowsItsRollback(): void
    {
        $old = $this->started();
        $this->clock->advance('+60 seconds');

        $this->pdo->beginTransaction();
        $outcome = $this->service->startFlow($this->actor(), $this->email(), ownership: TransactionOwnershipEnum::Consumer);
        self::assertInstanceOf(StartedDTO::class, $outcome);
        $this->assertFlow($this->latestOrFail(), $outcome->flowId, 3, live: true, exhausted: false);
        self::assertTrue($this->pdo->inTransaction());
        $this->pdo->rollBack();

        $this->assertFlow($this->latestOrFail(), $old, 3, live: true, exhausted: false);
    }

    /** A flow another transaction holds locked is read without waiting: the read takes no lock and asks for none. */
    public function testItNeverWaitsForALockHeldElsewhere(): void
    {
        $flow = $this->started();
        $this->holdScopeLocks();
        $this->holdFlowLock($flow->value);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->assertFlow($this->latestOrFail(), $flow, 3, live: true, exhausted: false);
    }

    /** It is always the database: a cache that fails on every call is never asked. */
    public function testItNeverUsesTheReadCache(): void
    {
        $logger = new \Maatify\Verification\Tests\Support\CollectingLogger();
        $service = $this->build(cache: new \Maatify\Verification\Tests\Support\BrokenReadCache(), logger: $logger);
        $flow = $this->started();

        self::assertSame($flow->value, $service->latestFlow($this->actor(), $this->email())?->flowId->value);
        self::assertSame([], $logger->lines, 'A cache call would have failed and been logged.');
    }
}
