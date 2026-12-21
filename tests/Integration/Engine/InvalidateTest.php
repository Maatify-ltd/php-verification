<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\FlowInvalidatedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\RecordingCache;

/**
 * `invalidateAllFor` (design 3.8, D16, D22): every live flow ends `invalidated` under its scope's lock, every
 * protection record stays, and nothing is created.
 */
final class InvalidateTest extends EngineTestCase
{
    public function testItInvalidatesTheLiveFlowAndKeepsEveryProtectionRecord(): void
    {
        $issued = $this->issued();
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal()))));

        $report = $this->service->invalidateAllFor($this->actor(), $this->email());

        self::assertSame(1, $report->flowsInvalidated);
        self::assertFalse($report->cacheCleanupFailed);
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($issued->flowId));
        self::assertNull($this->flowRow($issued->flowId)['active_slot']);
        self::assertNotNull($this->flowRow($issued->flowId)['ended_at']);
        self::assertSame(1, $this->countRows(Tables::LEDGER), 'The ledger entry stays.');
        self::assertSame(1, $this->countRows(Tables::SCOPES), 'The scope stays.');
        self::assertSame(1, $this->countRows(Tables::CODES), 'The stored fingerprint stays.');
        self::assertSame(1, $this->intCol($this->scopeRow(), 'failure_total'), 'The guess budget is untouched.');
    }

    public function testTheInvalidatedCodeIsNoLongerAcceptedAndTheAttemptIsCharged(): void
    {
        $issued = $this->issued();
        $this->service->invalidateAllFor($this->actor(), $this->email());

        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())));
        self::assertSame(1, $this->intCol($this->scopeRow(), 'failure_total'));
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($issued->flowId));
    }

    public function testTheCooldownStillHoldsAfterTheInvalidation(): void
    {
        $this->issued();
        $this->service->invalidateAllFor($this->actor(), $this->email());

        self::assertInstanceOf(CooldownActiveDTO::class, $this->service->startFlow($this->actor(), $this->email()));
    }

    public function testAnOpenFlowWithoutACodeIsInvalidatedAndNeverMaterializes(): void
    {
        $flow = $this->started();

        self::assertSame(1, $this->service->invalidateAllFor($this->actor(), $this->email())->flowsInvalidated);
        self::assertSame(FlowInvalidatedException::class, $this->thrown(fn() => $this->service->materialize($flow)));
        self::assertSame(0, $this->countRows(Tables::CODES), 'No code was issued after the invalidation.');
    }

    public function testWithoutAPurposeEveryScopeOfTheActorIsInvalidatedAndNoOtherActor(): void
    {
        $email = $this->issued();
        $outcome = $this->service->issue($this->actor(), $this->reset());
        $other = $this->issued('7');

        $report = $this->service->invalidateAllFor($this->actor());

        self::assertSame(2, $report->flowsInvalidated);
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($email->flowId));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($other->flowId), 'Another actor is untouched.');
        self::assertInstanceOf(IssuedDTO::class, $outcome);
    }

    public function testWithAPurposeOnlyThatScopeIsInvalidated(): void
    {
        $email = $this->issued();
        $reset = $this->service->issue($this->actor(), $this->reset());

        self::assertSame(1, $this->service->invalidateAllFor($this->actor(), $this->reset())->flowsInvalidated);
        self::assertSame(FlowStateEnum::Active, $this->stateOf($email->flowId));
        self::assertSame(2, $this->countRows(Tables::SCOPES), 'Both scopes exist.');
        self::assertInstanceOf(IssuedDTO::class, $reset);
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($reset->code->flowId));
    }

    public function testAnUnknownScopeIsReportedAsZeroAndNeverCreated(): void
    {
        $report = $this->service->invalidateAllFor($this->actor('nobody'), $this->email());

        self::assertSame(0, $report->flowsInvalidated);
        self::assertSame(0, $this->countRows(Tables::SCOPES));
        self::assertSame(0, $this->service->invalidateAllFor($this->actor('nobody'))->flowsInvalidated);
    }

    public function testEndedFlowsAreNeitherTouchedNorCounted(): void
    {
        $issued = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $issued->reveal());

        self::assertSame(0, $this->service->invalidateAllFor($this->actor(), $this->email())->flowsInvalidated);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
    }

    public function testAReservedFlowIsInvalidatedToo(): void
    {
        $issued = $this->issued();
        $this->pdo->exec(
            "UPDATE `" . Tables::LEDGER . "` SET `state` = 'consuming', `consume_token` = 't', "
            . "`consume_until` = '2026-06-01 10:05:00.000000', `budget_mark` = 0 WHERE `id` = " . $issued->flowId->value,
        );

        self::assertSame(1, $this->service->invalidateAllFor($this->actor(), $this->email())->flowsInvalidated);
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($issued->flowId));
        self::assertNull($this->flowRow($issued->flowId)['consume_token'], 'The reservation proof is gone.');
        self::assertNull($this->flowRow($issued->flowId)['active_slot']);
    }

    public function testAPurposeThatIsNoLongerRegisteredCanStillBeInvalidated(): void
    {
        $issued = $this->issued();
        $withoutEmail = $this->build([Policies::reset()]);

        self::assertSame(1, $withoutEmail->invalidateAllFor($this->actor(), $this->email())->flowsInvalidated);
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($issued->flowId));
    }

    public function testOwnershipRules(): void
    {
        $this->pdo->beginTransaction();
        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->invalidateAllFor($this->actor(), $this->email())));
        $this->pdo->rollBack();

        self::assertSame(
            NoActiveTransactionException::class,
            $this->thrown(fn() => $this->service->invalidateAllFor($this->actor(), $this->email(), TransactionOwnershipEnum::Consumer)),
        );
    }

    public function testConsumerOwnershipJoinsTheConsumersTransactionAndRollsBackWithIt(): void
    {
        $issued = $this->issued();

        $this->pdo->beginTransaction();
        $report = $this->service->invalidateAllFor($this->actor(), $this->email(), TransactionOwnershipEnum::Consumer);
        self::assertSame(1, $report->flowsInvalidated);
        self::assertTrue($this->pdo->inTransaction(), 'The library neither commits nor rolls back a consumer-owned transaction.');
        $this->pdo->rollBack();

        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId));

        $this->pdo->beginTransaction();
        $this->service->invalidateAllFor($this->actor(), $this->email(), TransactionOwnershipEnum::Consumer);
        $this->pdo->commit();

        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($issued->flowId));
    }

    public function testTheCacheIsDroppedAfterTheCommitOnlyWhenSomethingWasInvalidated(): void
    {
        $cache = new RecordingCache();
        $service = $this->build(cache: $cache);
        $service->issue($this->actor(), $this->email());
        $cache->dropped = []; // the setup's own writes dropped the actor too (P6); only what follows is under test

        $service->invalidateAllFor($this->actor('nobody'), $this->email());
        self::assertSame([], $cache->dropped, 'Nothing changed, so nothing is dropped.');

        $service->invalidateAllFor($this->actor(), $this->email());
        self::assertSame([$this->actor()->canonical()], $cache->dropped);
    }

    public function testAFailingCacheNeverUndoesTheInvalidationAndIsReported(): void
    {
        $service = $this->build(cache: new RecordingCache(failing: true));
        $outcome = $service->issue($this->actor(), $this->email());
        self::assertInstanceOf(IssuedDTO::class, $outcome);

        $report = $service->invalidateAllFor($this->actor(), $this->email());

        self::assertSame(1, $report->flowsInvalidated);
        self::assertTrue($report->cacheCleanupFailed);
        self::assertSame(1, $this->countRows(Tables::LEDGER));
        self::assertSame(
            ['invalidated'],
            array_map(fn(array $row): string => (string) $this->strCol($row, 'state'), $this->rows('SELECT `state` FROM `' . Tables::LEDGER . '`')),
        );
    }

    /**
     * F8-R1-03: scope A commits its invalidation, then scope B fails on a lock. The change in A is permanent, so
     * the cache is still dropped, and the original failure is the one the caller sees.
     */
    public function testACommittedScopeStillDropsTheCacheWhenALaterScopeFails(): void
    {
        $cache = new RecordingCache();
        $service = $this->build(cache: $cache);
        $first = $service->issue($this->actor(), $this->email());
        $second = $service->issue($this->actor(), $this->reset());
        self::assertInstanceOf(IssuedDTO::class, $first);
        self::assertInstanceOf(IssuedDTO::class, $second);
        $cache->dropped = []; // the setup's own writes dropped the actor too (P6); only what follows is under test
        $this->holdOneScopeLock($this->intCol($this->scopeRow('42', 'password_reset'), 'id'));
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        self::assertSame(VerificationInfrastructureException::class, $this->thrown(fn() => $service->invalidateAllFor($this->actor())));

        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($first->code->flowId), 'Scope A committed.');
        self::assertSame(FlowStateEnum::Active, $this->stateOf($second->code->flowId), 'Scope B did not.');
        self::assertSame([$this->actor()->canonical()], $cache->dropped, 'The cache is dropped for what did commit.');
    }

    public function testAFailureBeforeAnyCommitDropsNoCache(): void
    {
        $cache = new RecordingCache();
        $service = $this->build(cache: $cache);
        $service->issue($this->actor(), $this->email());
        $cache->dropped = []; // the setup's own writes dropped the actor too (P6); only what follows is under test
        $this->holdOneScopeLock($this->intCol($this->scopeRow(), 'id'));
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        self::assertSame(VerificationInfrastructureException::class, $this->thrown(fn() => $service->invalidateAllFor($this->actor())));
        self::assertSame([], $cache->dropped);
    }

    public function testConsumerOwnershipLeavesTheCacheToTheConsumer(): void
    {
        $cache = new RecordingCache();
        $service = $this->build(cache: $cache);
        $service->issue($this->actor(), $this->email());
        $cache->dropped = []; // the setup's own writes dropped the actor too (P6); only what follows is under test

        $this->pdo->beginTransaction();
        $service->invalidateAllFor($this->actor(), $this->email(), TransactionOwnershipEnum::Consumer);
        $this->pdo->commit();

        self::assertSame([], $cache->dropped, 'The library cannot know when the consumer commits.');
    }
}
