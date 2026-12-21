<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Service\PurgeExpiredCodes;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\RetentionTooShortException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\Tests\Support\Policies;

/**
 * The periodic purge (design 3.3): ends what is past its time, deletes only what no protection counts any more,
 * and never waits for a row another transaction holds.
 */
final class PurgeTest extends EngineTestCase
{
    private const int DAY = 86400;

    private function purge(int $batch = 200): PurgeExpiredCodes
    {
        return VerificationFactory::purgeFromPdo(
            $this->pdo,
            new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
            $this->clock,
            batchSize: $batch,
        );
    }

    /**
     * Inserts a ledger row by hand in a state the engine cannot reach yet, aged `$ageSeconds` before now.
     *
     * @return int The new flow id.
     */
    private function row(int $scopeId, string $state, int $ageSeconds, ?int $budgetMark = null): int
    {
        $live = in_array($state, ['open', 'active', 'consuming'], true);
        $created = $this->clock->now()->modify('-' . $ageSeconds . ' seconds');
        $fmt = static fn(\DateTimeImmutable $at): string => $at->format('Y-m-d H:i:s.u');
        $statement = $this->pdo->prepare(
            'INSERT INTO `' . Tables::LEDGER . '` (`scope_id`, `state`, `active_slot`, `created_at`, `expires_at`, `ended_at`, `max_attempts`, `consume_token`, `consume_until`, `budget_mark`) '
            . 'VALUES (:scope, :state, :slot, :created, :expires, :ended, 3, :token, :until, :mark)',
        );
        $statement->execute([
            'scope' => $scopeId,
            'state' => $state,
            'slot' => $live ? 1 : null,
            'created' => $fmt($created),
            'expires' => $fmt($created->modify('+600 seconds')),
            'ended' => $live ? null : $fmt($created->modify('+60 seconds')),
            'token' => $state === 'consuming' ? 'tok' : null,
            'until' => $state === 'consuming' ? $fmt($created->modify('+300 seconds')) : null,
            'mark' => $state === 'consuming' ? 0 : $budgetMark,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function scopeId(): int
    {
        $this->started();

        return $this->intCol($this->scopeRow(), 'id');
    }

    /** A scope with its auto-created open flow removed, so a test controls every row of it. */
    private function bareScope(): int
    {
        $scope = $this->scopeId();
        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '` WHERE `scope_id` = ' . $scope);

        return $scope;
    }

    public function testTheMinimumRetentionIsTheLongestCountingWindow(): void
    {
        self::assertSame(self::DAY, $this->purge()->minimumRetentionSeconds());
    }

    public function testAShorterRetentionIsRefusedAndNothingIsDeleted(): void
    {
        $scope = $this->bareScope();
        $old = $this->row($scope, 'expired', 10 * self::DAY);

        self::assertSame(RetentionTooShortException::class, $this->thrown(fn() => $this->purge()->run(self::DAY - 1)));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($old));
    }

    public function testItRefusesToRunInsideAnOpenTransaction(): void
    {
        $this->pdo->beginTransaction();
        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->purge()->run(self::DAY)));
        $this->pdo->rollBack();
    }

    public function testBatchSizesOutOfRangeAreRefused(): void
    {
        self::assertSame(InvalidValueException::class, $this->thrown(fn() => $this->purge(0)));
        self::assertSame(InvalidValueException::class, $this->thrown(fn() => $this->purge(1001)));
    }

    public function testEndedFlowsOlderThanTheRetentionAreDeletedWithTheirCodes(): void
    {
        $issued = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $issued->reveal());
        $this->clock->advance('+3 days');

        $report = $this->purge()->run(self::DAY);

        self::assertSame(1, $report->flowsDeleted);
        self::assertSame(1, $report->codesDeleted);
        self::assertSame(1, $report->scopesDeleted, 'The scope goes once nothing refers to it and its window is over.');
        self::assertSame(0, $this->countRows(Tables::LEDGER));
        self::assertSame(0, $this->countRows(Tables::CODES));
        self::assertSame(0, $this->countRows(Tables::SCOPES));
    }

    public function testEndedFlowsInsideTheRetentionAreKept(): void
    {
        $scope = $this->bareScope();
        $recent = $this->row($scope, 'expired', self::DAY - 3600);
        $old = $this->row($scope, 'expired', self::DAY + 3600);

        $report = $this->purge()->run(self::DAY);

        self::assertSame(1, $report->flowsDeleted);
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($recent), 'The ledger still counts it.');
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $old));
        self::assertSame(0, $report->scopesDeleted, 'A scope with a ledger row is never deleted.');
    }

    public function testAStillValidActiveCodeIsNeverDeleted(): void
    {
        $issued = $this->issued();
        $this->clock->advance('+5 minutes');

        $report = $this->purge()->run(self::DAY);

        self::assertSame(0, $report->flowsDeleted);
        self::assertSame(0, $report->flowsExpired);
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId));
        self::assertSame(1, $this->countRows(Tables::CODES));
    }

    public function testALiveFlowPastItsTtlBecomesExpiredAndIsDeletedOnlyAfterTheRetention(): void
    {
        $issued = $this->issued();
        $open = $this->started('7');
        $this->clock->advance('+11 minutes');

        $report = $this->purge()->run(self::DAY);

        self::assertSame(2, $report->flowsExpired);
        self::assertSame(0, $report->flowsDeleted);
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($issued->flowId));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($open));
        self::assertNull($this->flowRow($open)['active_slot'], 'The slot is released.');

        $this->clock->advance('+2 days');
        $later = $this->purge()->run(self::DAY);

        self::assertSame(2, $later->flowsDeleted);
        self::assertSame(1, $later->codesDeleted);
    }

    public function testAnExpiredReservationBecomesConsumeUnconfirmedAndAReservationInsideItsWindowIsUntouched(): void
    {
        $due = $this->row($this->bareScope(), 'consuming', 400);
        $inside = $this->row($this->bareScopeFor('9'), 'consuming', 100);

        $report = $this->purge()->run(self::DAY);

        self::assertSame(1, $report->reservationsUnconfirmed);
        self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $this->stateOf($due));
        self::assertNull($this->flowRow($due)['active_slot']);
        self::assertNull($this->flowRow($due)['consume_token']);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($inside), 'Its reservation has not ended.');
    }

    private function bareScopeFor(string $actorId): int
    {
        $this->started($actorId);
        $scope = $this->intCol($this->scopeRow($actorId), 'id');
        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '` WHERE `scope_id` = ' . $scope);

        return $scope;
    }

    public function testAConsumedFlowWithAPendingBudgetResetIsKeptUntilTheResetLands(): void
    {
        $scope = $this->bareScope();
        $this->pdo->exec('UPDATE `' . Tables::SCOPES . '` SET `failure_total` = 4, `failure_base` = 1 WHERE `id` = ' . $scope);
        $pending = $this->row($scope, 'consumed', 5 * self::DAY, budgetMark: 3);
        $settled = $this->row($scope, 'consumed', 5 * self::DAY, budgetMark: 1);

        $report = $this->purge()->run(self::DAY);

        self::assertSame(1, $report->flowsDeleted);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($pending), 'Its budget reset is still pending.');
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $settled));
        self::assertSame(0, $report->scopesDeleted);
    }

    public function testAScopeWithAnOpenBudgetWindowIsKeptEvenWithoutLedgerRows(): void
    {
        $scope = $this->bareScope();
        $this->pdo->exec('UPDATE `' . Tables::SCOPES . "` SET `failure_total` = 2, `failure_base` = 0, `failure_window_started_at` = '2026-06-01 09:50:00.000000' WHERE `id` = " . $scope);

        self::assertSame(0, $this->purge()->run(self::DAY)->scopesDeleted);
        self::assertSame(1, $this->countRows(Tables::SCOPES));

        $this->clock->advance('+3 days');

        self::assertSame(1, $this->purge()->run(self::DAY)->scopesDeleted);
        self::assertSame(0, $this->countRows(Tables::SCOPES));
    }

    /**
     * Phase 1 ends what is past its time, but a scope another transaction holds is skipped, and a reservation
     * can outlive the retention by its own end. In both cases a live row is old and still must never be deleted.
     */
    public function testAnOldLiveFlowIsNeverDeletedWhateverItsAge(): void
    {
        $reserved = $this->row($this->bareScope(), 'consuming', 5 * self::DAY);
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `consume_until` = '2026-06-01 10:05:00.000000' WHERE `id` = " . $reserved);
        $skipped = $this->row($this->bareScopeFor('9'), 'open', 5 * self::DAY);
        $this->holdScopeLocks();

        $report = $this->purge()->run(self::DAY);

        self::assertSame(0, $report->flowsDeleted);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reserved), 'The reservation has not ended yet.');
        self::assertSame(FlowStateEnum::Open, $this->stateOf($skipped), 'Its scope was locked elsewhere, so it was not even ended.');
    }

    public function testAScopeWithALiveFlowIsNeverDeleted(): void
    {
        $this->started();

        $report = $this->purge()->run(self::DAY);

        self::assertSame(0, $report->scopesDeleted);
        self::assertSame(1, $this->countRows(Tables::SCOPES));
    }

    public function testThePurgeNeverShortensTheCooldown(): void
    {
        $issued = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $issued->reveal());

        $this->purge()->run(self::DAY);

        self::assertInstanceOf(CooldownActiveDTO::class, $this->service->startFlow($this->actor(), $this->email()), 'The consumed flow is inside the retention, so it still counts.');
    }

    public function testItIsRepeatableAndBatchesCoverMoreRowsThanOneBatch(): void
    {
        $scope = $this->bareScope();

        for ($i = 0; $i < 25; ++$i) {
            $this->row($scope, 'expired', 5 * self::DAY);
        }

        $report = $this->purge(10)->run(self::DAY);

        self::assertSame(25, $report->flowsDeleted);
        self::assertSame(1, $report->scopesDeleted);
        self::assertSame(0, $this->purge(10)->run(self::DAY)->flowsDeleted);
    }

    /**
     * A row a consumer holds locked is skipped, never waited for: the purge returns at once with the rest done.
     */
    public function testARowLockedElsewhereIsSkippedNotWaitedFor(): void
    {
        $scope = $this->bareScope();
        $locked = $this->row($scope, 'expired', 5 * self::DAY);
        $free = $this->row($scope, 'expired', 5 * self::DAY);
        $this->holdFlowLock($locked);

        $started = microtime(true);
        $report = $this->purge()->run(self::DAY);
        $elapsed = microtime(true) - $started;

        self::assertLessThan(3.0, $elapsed, 'A purge never waits on a locked row (the lock wait timeout is far longer).');
        self::assertSame(1, $report->flowsDeleted);
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($locked));
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $free));
        self::assertSame(0, $report->scopesDeleted, 'The locked row still refers to the scope.');
    }

    /**
     * F8-R1-01: the scope is free but a consumer holds the due reservation's flow row. The purge skips that row
     * instead of waiting for it, leaves it untouched and still does the unrelated eligible work.
     */
    public function testADueReservationWhoseFlowRowIsLockedIsSkippedWithoutWaiting(): void
    {
        $locked = $this->row($this->bareScope(), 'consuming', 400);
        $unrelated = $this->started('9');
        $this->clock->advance('+11 minutes');
        $this->holdFlowLock($locked);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');

        $started = microtime(true);
        $report = $this->purge()->run(self::DAY);

        self::assertLessThan(2.0, microtime(true) - $started, 'The purge never waits on a consumer-held flow row.');
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($locked), 'The locked reservation is untouched.');
        self::assertSame(0, $report->reservationsUnconfirmed);
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($unrelated), 'Unrelated eligible work still progresses.');
        self::assertSame(1, $report->flowsExpired);
    }

    /**
     * F8-R1-02: a consumer holds a stored code row while its flow row is free. The purge defers that whole flow
     * (code and ledger entry together) instead of waiting, and deletes the rest.
     */
    public function testAFlowWhoseCodeRowIsLockedIsDeferredWholeAndNeverWaitedFor(): void
    {
        $locked = $this->issued();
        $this->clock->advance('+11 minutes');
        $free = $this->issued('7');
        $this->service->invalidateAllFor($this->actor('7'));
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `state` = 'expired', `active_slot` = NULL, `ended_at` = `created_at` WHERE `id` = " . $locked->flowId->value);
        $this->clock->advance('+3 days');
        $this->holdCodeLock($locked->flowId->value);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');

        $started = microtime(true);
        $report = $this->purge()->run(self::DAY);

        self::assertLessThan(2.0, microtime(true) - $started, 'No wait on a locked code row.');
        self::assertSame(1, $report->flowsDeleted);
        self::assertSame(1, $report->codesDeleted);
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $free->flowId->value));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($locked->flowId), 'The flow stays with its code.');
        self::assertCount(1, $this->rows('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $locked->flowId->value));
    }

    /**
     * F8-R2-01: with one row per batch, a locked earlier candidate must not hide eligible work behind it. The
     * traversal advances past what it could not touch, in the same run and without waiting.
     */
    public function testALockedDueReservationDoesNotStarveALaterScopeWithOneRowPerBatch(): void
    {
        $locked = $this->row($this->bareScope(), 'consuming', 400);
        $later = $this->started('9');
        $this->clock->advance('+11 minutes');
        $this->holdFlowLock($locked);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');

        $started = microtime(true);
        $report = $this->purge(1)->run(self::DAY);

        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($locked));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($later), 'The later scope is reached in the same run.');
        self::assertSame(1, $report->flowsExpired);
    }

    public function testALockedCodeInTheFirstBatchDoesNotStarveALaterDeletableFlowWithOneRowPerBatch(): void
    {
        $locked = $this->issued();
        $this->clock->advance('+2 minutes');
        $later = $this->issued('7');
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `state` = 'expired', `active_slot` = NULL, `ended_at` = `created_at`");
        $this->clock->advance('+3 days');
        $this->holdCodeLock($locked->flowId->value);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');

        $started = microtime(true);
        $report = $this->purge(1)->run(self::DAY);

        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertSame(1, $report->flowsDeleted);
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $later->flowId->value));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($locked->flowId), 'The deferred flow keeps its code.');
        self::assertCount(1, $this->rows('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $locked->flowId->value));
    }

    public function testDueScopesBeyondOneBatchAreAllEndedInOneRunAndTheWalkTerminates(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->started('s' . $i);
        }

        $this->clock->advance('+11 minutes');
        $report = $this->purge(10)->run(self::DAY);

        self::assertSame(25, $report->flowsExpired);
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . "` WHERE `state` <> 'expired'"));
    }

    public function testTheWalkIsBoundedByTheBatchCeiling(): void
    {
        for ($i = 1; $i <= 12; ++$i) {
            $this->started('c' . $i);
        }

        $this->clock->advance('+11 minutes');
        $capped = VerificationFactory::purgeFromPdo(
            $this->pdo,
            new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
            $this->clock,
            batchSize: 5,
            maxBatches: 2,
        );

        self::assertSame(10, $capped->run(self::DAY)->flowsExpired, 'Two batches of five; the rest waits for the next run.');
        self::assertSame(2, $capped->run(self::DAY)->flowsExpired);
    }

    public function testALockedLedgerRowInTheFirstBatchDoesNotStarveALaterDeletableFlowWithOneRowPerBatch(): void
    {
        $scope = $this->bareScope();
        $locked = $this->row($scope, 'expired', 5 * self::DAY);
        $later = $this->row($scope, 'expired', 5 * self::DAY);
        $this->holdFlowLock($locked);

        $report = $this->purge(1)->run(self::DAY);

        self::assertSame(1, $report->flowsDeleted);
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $later));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($locked));
    }

    /**
     * The third paging site of the purge (idle scopes) has no deferral step: every row it returns is deleted, and
     * rows another transaction holds are skipped by `SKIP LOCKED` before the batch is counted. A locked first
     * scope therefore cannot hide a later one, with one row per batch.
     */
    public function testALockedIdleScopeInTheFirstBatchDoesNotStarveALaterIdleScopeWithOneRowPerBatch(): void
    {
        $locked = $this->bareScopeFor('idle-1');
        $later = $this->bareScopeFor('idle-2');
        $this->clock->advance('+3 days');
        $this->holdOneScopeLock($locked);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');

        $started = microtime(true);
        $this->purge(1)->run(self::DAY);

        self::assertLessThan(2.0, microtime(true) - $started, 'No wait on a locked scope.');
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `id` = ' . $later), 'The later idle scope is reached in the same run.');
        self::assertCount(1, $this->rows('SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `id` = ' . $locked), 'The locked scope is left for the next run.');
    }

    public function testAScopeLockedByAnotherTransactionIsSkippedForTheDueFlowsAndLeftAlone(): void
    {
        $issued = $this->issued();
        $this->clock->advance('+11 minutes');
        $this->holdScopeLocks();

        $started = microtime(true);
        $report = $this->purge()->run(self::DAY);

        self::assertLessThan(3.0, microtime(true) - $started);
        self::assertSame(0, $report->flowsExpired);
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId), 'Left for the next run.');
    }
}
