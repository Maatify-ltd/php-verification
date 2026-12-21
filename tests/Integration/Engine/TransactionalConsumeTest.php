<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Exception\ConsumptionNotReservedException;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Support\IniSetting;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\RecordingCache;
use Maatify\Verification\ValueObject\FlowId;
use PDO;

/**
 * `TransactionalConsume` on the library's code and a real MariaDB (design 3.8a, D19-D22; gate G5, items a-g and
 * F19-01). The consumer is `$this->pdo` with `$this->service`; the library's own connection is a second PDO, so a
 * consumer transaction that is still open really is another transaction to the database.
 */
final class TransactionalConsumeTest extends EngineTestCase
{
    private PDO $libraryPdo;
    private CoreVerificationService $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->libraryPdo = IntegrationDatabase::connect();
        $this->library = $this->build(pdo: $this->libraryPdo);
    }

    protected function tearDown(): void
    {
        foreach ([$this->pdo, $this->libraryPdo] as $connection) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }

        parent::tearDown();
    }

    /**
     * Issues a code and reserves it through the library's connection.
     *
     * @return array{ConsumeReservation, IssuedCode}
     */
    private function reserved(?CoreVerificationService $service = null): array
    {
        $issued = $this->issued();
        $success = ($service ?? $this->library)->verify(
            $this->actor(),
            $this->email(),
            $issued->reveal(),
            mode: ConsumeModeEnum::TransactionalConsume,
        );

        self::assertTrue($success->isReserved());
        self::assertInstanceOf(ConsumeReservation::class, $success->reservation);

        return [$success->reservation, $issued];
    }

    private function finalizeInTransaction(ConsumeReservation $reservation): void
    {
        $this->pdo->beginTransaction();
        $this->service->finalizeConsumption($reservation);
    }

    private function shortLockWait(PDO $connection): void
    {
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 3');
    }

    // ---- the reservation -------------------------------------------------------------------------------------

    public function testTheReservationHoldsTheFlowWithoutChargingAnAttemptOrTheBudget(): void
    {
        $issued = $this->issued();
        self::assertSame(0, $this->intCol($this->scopeRow(), 'failure_total'));

        $success = $this->library->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume);

        self::assertTrue($success->isReserved());
        $row = $this->flowRow($issued->flowId);
        self::assertSame('consuming', $row['state']);
        self::assertSame(1, $this->intCol($row, 'active_slot'), 'The reserved flow still holds the live slot.');
        self::assertNull($row['ended_at']);
        self::assertNotNull($row['code_id'], 'The stored code stays.');
        self::assertSame(0, $this->intCol($row, 'flow_attempts'), 'A successful check is not a guess.');
        self::assertSame(0, $this->intCol($this->scopeRow(), 'failure_total'));
        self::assertSame(0, $this->intCol($this->scopeRow(), 'failure_base'));
        self::assertSame(0, $this->intCol($row, 'budget_mark'), 'The mark is the failure total at reservation.');
        self::assertNotNull($row['consume_token']);
        self::assertSame('2026-06-01 10:00:30.000000', $row['consume_until']);
        self::assertSame('2026-06-01 10:00:30.000000', $success->reservation?->consumeUntil->format('Y-m-d H:i:s.u'));
    }

    public function testTheReservationNeverOutlivesTheFlow(): void
    {
        $service = $this->build(pdo: $this->libraryPdo, reservationSeconds: 3600);
        [$reservation] = $this->reserved($service);

        self::assertSame('2026-06-01 10:10:00.000000', $this->flowRow($reservation->flowId)['consume_until'], 'Capped at the flow expiry.');
    }

    public function testTheReservationLengthIsRefusedWhenOutOfRange(): void
    {
        foreach ([0, -1, CoreVerificationService::MAX_RESERVATION_SECONDS + 1] as $seconds) {
            self::assertSame(InvalidValueException::class, $this->thrown(fn() => $this->build(reservationSeconds: $seconds)), (string) $seconds);
        }
    }

    // ---- (b) finalize inside the consumer's transaction ---------------------------------------------------------

    public function testFinalizeNeedsAnOpenConsumerTransactionAndChangesNothingWithoutOne(): void
    {
        [$reservation] = $this->reserved();

        self::assertSame(NoActiveTransactionException::class, $this->thrown(fn() => $this->service->finalizeConsumption($reservation)));
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));
    }

    public function testFinalizeThenCommitConsumesTheFlowAndFreesTheSlot(): void
    {
        [$reservation] = $this->reserved();

        $this->finalizeInTransaction($reservation);
        $this->pdo->commit();

        $row = $this->flowRow($reservation->flowId);
        self::assertSame('consumed', $row['state']);
        self::assertNull($row['active_slot']);
        self::assertNotNull($row['ended_at']);
        self::assertNull($row['consume_token'], 'No reservation proof outlives the consumption.');
    }

    public function testFinalizeThenRollbackLeavesTheFlowReserved(): void
    {
        [$reservation] = $this->reserved();

        $this->finalizeInTransaction($reservation);
        $this->pdo->rollBack();

        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));
    }

    public function testAFlowIsConsumedOnceAndASecondFinalizeFailsClosed(): void
    {
        [$reservation] = $this->reserved();
        $this->finalizeInTransaction($reservation);
        $this->pdo->commit();

        $this->pdo->beginTransaction();
        self::assertSame(ConsumptionNotReservedException::class, $this->thrown(fn() => $this->service->finalizeConsumption($reservation)));
        $this->pdo->rollBack();
    }

    public function testAForgedTokenFinalizesNothing(): void
    {
        [$reservation] = $this->reserved();
        $forged = new ConsumeReservation($reservation->flowId, str_repeat('0', 48), $reservation->consumeUntil);

        $this->pdo->beginTransaction();
        self::assertSame(ConsumptionNotReservedException::class, $this->thrown(fn() => $this->service->finalizeConsumption($forged)));
        $this->pdo->rollBack();

        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));
    }

    /**
     * The reservation token is a proof of the consumer's right to finalize: an exception that carries the call
     * arguments of its stack (the default of a development PHP) must not carry it from any frame.
     */
    public function testAFailureInsideFinalizeNeverCarriesTheTokenInItsTrace(): void
    {
        // The setting is changed for the whole preparation too: a failure while reserving or locking must not leak it.
        IniSetting::during('zend.exception_ignore_args', '0', function (): void {
            [$reservation] = $this->reserved();
            $holder = $this->holdFlowLock($reservation->flowId->value);

            try {
                $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
                $this->pdo->beginTransaction();

                try {
                    $this->service->finalizeConsumption($reservation);
                    self::fail('The finalize was expected to time out on the held row.');
                } catch (\PDOException $exception) {
                    // Inside the consumer's transaction a lock wait timeout rolls back only its statement, so the
                    // original storage exception reaches the consumer; its trace must not carry the token either.
                    self::assertNotNull($exception->errorInfo);
                    self::assertSame(1205, $exception->errorInfo[1]);
                    self::assertFalse($this->traceCarries($exception, $reservation->token()), 'The token is in a trace frame.');
                } finally {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                }
            } finally {
                $holder->rollBack();
            }
        });
    }

    private function traceCarries(\Throwable $exception, string $needle): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    if ($argument === $needle) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    // ---- (a) the row lock and the release ---------------------------------------------------------------------

    public function testReleaseWhileTheConsumerTransactionIsOpenIsRefusedWithoutWaitingAndAfterCommitItFindsTheFlowConsumed(): void
    {
        [$reservation] = $this->reserved();
        $this->finalizeInTransaction($reservation);

        $started = microtime(true);
        $restored = $this->library->releaseConsumption($reservation);

        self::assertFalse($restored);
        self::assertLessThan(2.0, microtime(true) - $started, 'The release does not wait for the consumer.');

        $this->pdo->commit();

        self::assertFalse($this->library->releaseConsumption($reservation));
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
    }

    public function testReleaseAfterAConfirmedRollbackRestoresTheFlowKeepingItsSlotAndCode(): void
    {
        [$reservation, $issued] = $this->reserved();
        $this->finalizeInTransaction($reservation);
        $this->pdo->rollBack();

        self::assertTrue($this->library->releaseConsumption($reservation));

        $row = $this->flowRow($reservation->flowId);
        self::assertSame('active', $row['state']);
        self::assertSame(1, $this->intCol($row, 'active_slot'), 'The release keeps the slot (D22).');
        self::assertNotNull($row['code_id']);
        self::assertNull($row['consume_token']);
        self::assertNull($row['budget_mark'], 'A later reservation takes a new mark.');

        $again = $this->library->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        self::assertTrue($again->isReserved());
        self::assertNotSame($reservation->token(), $again->reservation?->token(), 'A new reservation, a new token.');
        self::assertFalse($this->library->releaseConsumption($reservation), 'The old reservation is spent.');
    }

    public function testReleaseTwiceRestoresOnce(): void
    {
        [$reservation] = $this->reserved();

        self::assertTrue($this->library->releaseConsumption($reservation));
        self::assertFalse($this->library->releaseConsumption($reservation));
    }

    // ---- (e) the clock -----------------------------------------------------------------------------------------

    public function testFinalizeAfterTheReservationEndedFailsClosedAndReleaseDoesNotRestore(): void
    {
        [$reservation] = $this->reserved();
        $this->clock->advance('+31 seconds');

        $this->pdo->beginTransaction();
        self::assertSame(ConsumptionNotReservedException::class, $this->thrown(fn() => $this->service->finalizeConsumption($reservation)));
        $this->pdo->rollBack();

        self::assertFalse($this->library->releaseConsumption($reservation));
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId), 'Nothing ended it yet.');
    }

    public function testTheLastInstantBeforeTheReservationEndsStillFinalizes(): void
    {
        [$reservation] = $this->reserved();
        $this->clock->advance('+29 seconds');

        $this->finalizeInTransaction($reservation);
        $this->pdo->commit();

        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
    }

    // ---- (f) no double consumption and no revival ------------------------------------------------------------------

    public function testAnotherAttemptWithTheSameCodeWhileReservedIsRefusedAndCountedAsAFailure(): void
    {
        [$reservation, $issued] = $this->reserved();

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)),
        );
        self::assertSame(1, $this->intCol($this->scopeRow(), 'failure_total'), 'A neutral refusal is charged like a wrong code.');
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));
    }

    public function testAnImmediateVerifyCannotConsumeAReservedFlow(): void
    {
        [$reservation, $issued] = $this->reserved();

        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $issued->reveal())));
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));
    }

    public function testAnEndedReservationBecomesTerminalAndIsNeverRevived(): void
    {
        [$reservation, $issued] = $this->reserved();
        $this->clock->advance('+2 minutes');

        $outcome = $this->library->startFlow($this->actor(), $this->email());

        self::assertInstanceOf(StartedDTO::class, $outcome, 'The ended reservation freed the slot.');
        self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $this->stateOf($reservation->flowId));
        self::assertNull($this->flowRow($reservation->flowId)['active_slot']);

        $this->pdo->beginTransaction();
        self::assertSame(ConsumptionNotReservedException::class, $this->thrown(fn() => $this->service->finalizeConsumption($reservation)));
        $this->pdo->rollBack();
        self::assertFalse($this->library->releaseConsumption($reservation));
        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $issued->reveal(), $reservation->flowId)),
        );
        self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $this->stateOf($reservation->flowId), 'Never back to active.');
    }

    public function testVerifyEndsAnEndedReservationToo(): void
    {
        [$reservation, $issued] = $this->reserved();
        $this->clock->advance('+2 minutes');

        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $issued->reveal())));
        self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $this->stateOf($reservation->flowId));
    }

    public function testInvalidationEndsAReservationAndItCanNeitherFinalizeNorBeReleased(): void
    {
        [$reservation] = $this->reserved();

        self::assertSame(1, $this->library->invalidateAllFor($this->actor())->flowsInvalidated);
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($reservation->flowId));

        $this->pdo->beginTransaction();
        self::assertSame(ConsumptionNotReservedException::class, $this->thrown(fn() => $this->service->finalizeConsumption($reservation)));
        $this->pdo->rollBack();
        self::assertFalse($this->library->releaseConsumption($reservation));
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($reservation->flowId));
    }

    public function testInvalidationWaitsForTheConsumersRowLockAndThenFindsTheFlowConsumed(): void
    {
        [$reservation] = $this->reserved();
        $this->finalizeInTransaction($reservation);
        $this->shortLockWait($this->libraryPdo);

        self::assertSame(VerificationInfrastructureException::class, $this->thrown(fn() => $this->library->invalidateAllFor($this->actor())));

        $this->pdo->commit();

        self::assertSame(0, $this->library->invalidateAllFor($this->actor())->flowsInvalidated);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId), 'An invalidation never undoes a consumption.');
    }

    public function testErasureSkipsTheConsumersRowAndFinishesAfterItsCommit(): void
    {
        [$reservation] = $this->reserved();
        $this->finalizeInTransaction($reservation);

        $started = microtime(true);
        $report = $this->library->eraseActor($this->actor());

        self::assertLessThan(2.0, microtime(true) - $started, 'No wait on the consumer.');
        self::assertSame(ErasureStatusEnum::Failed, $report->database);

        $this->pdo->commit();

        self::assertTrue($this->library->eraseActor($this->actor())->isComplete());
        self::assertSame(0, $this->countRows(Tables::LEDGER));
    }

    // ---- D22: the reserved flow and the slot -----------------------------------------------------------------------

    public function testStartingAFlowDuringAReservationIsRefusedAndNeverSupersedesIt(): void
    {
        $service = $this->build(pdo: $this->libraryPdo, reservationSeconds: 900);
        [$reservation] = $this->reserved($service);
        $this->clock->advance('+2 minutes');

        $outcome = $service->startFlow($this->actor(), $this->email());

        self::assertInstanceOf(AlreadyActiveDTO::class, $outcome, 'The caller sees the same neutral answer as for an active flow.');
        self::assertSame($reservation->flowId->value, $outcome->currentFlowId?->value);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));
        self::assertSame(1, $this->countLive());
    }

    public function testAReleaseKeepsTheSlotSoNoSecondLiveFlowExists(): void
    {
        $service = $this->build(pdo: $this->libraryPdo, reservationSeconds: 900);
        [$reservation] = $this->reserved($service);
        self::assertTrue($service->releaseConsumption($reservation));
        $this->clock->advance('+2 minutes');

        self::assertSame(1, $this->countLive(), 'The slot is still held after the release.');
        self::assertInstanceOf(AlreadyActiveDTO::class, $service->startFlow($this->actor(), $this->email(), IssueModeEnum::OnlyIfNoActive));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($reservation->flowId));
    }

    public function testAnEndedReservationThatAConsumerHoldsLockedIsNeverWaitedForAndFreesNothing(): void
    {
        [$reservation] = $this->reserved();
        $holder = $this->holdFlowLock($reservation->flowId->value);
        $this->clock->advance('+2 minutes');

        $started = microtime(true);
        $outcome = $this->library->startFlow($this->actor(), $this->email());

        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertInstanceOf(AlreadyActiveDTO::class, $outcome);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));

        $holder->rollBack();

        self::assertInstanceOf(StartedDTO::class, $this->library->startFlow($this->actor(), $this->email()));
        self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $this->stateOf($reservation->flowId));
    }

    public function testVerifyMaterializeAndReleaseIssuanceNeverWaitForAReservedRowAConsumerHolds(): void
    {
        [$reservation, $issued] = $this->reserved();
        $this->holdFlowLock($reservation->flowId->value);
        $this->shortLockWait($this->libraryPdo);

        $started = microtime(true);
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $issued->reveal(), $reservation->flowId)));
        self::assertSame(FlowAlreadyMaterializedException::class, $this->thrown(fn() => $this->library->materialize($reservation->flowId)));
        self::assertFalse($this->library->releaseIssuance($issued));

        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));
    }

    // ---- F19-01: the budget ------------------------------------------------------------------------------------------

    /** @return array{int, int} */
    private function scopeFailures(): array
    {
        $row = $this->scopeRow();

        return [$this->intCol($row, 'failure_total'), $this->intCol($row, 'failure_base')];
    }

    public function testAFailureRecordedAfterTheReservationStaysCountedAfterTheConsumptionCommits(): void
    {
        $issued = $this->issued();
        $good = $issued->reveal();

        for ($i = 0; $i < 2; ++$i) {
            $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $this->wrong($good)));
        }

        $reservation = $this->library->verify($this->actor(), $this->email(), $good, mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);
        self::assertSame(2, $this->intCol($this->flowRow($reservation->flowId), 'budget_mark'));

        $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $good));
        self::assertSame([3, 0], $this->scopeFailures());

        $this->finalizeInTransaction($reservation);
        self::assertSame([3, 0], $this->scopeFailures(), 'The finalize writes no budget: it never touches the scope.');
        $this->pdo->commit();

        $this->clock->advance('+2 minutes');
        self::assertInstanceOf(StartedDTO::class, $this->library->startFlow($this->actor(), $this->email()));
        self::assertSame([3, 2], $this->scopeFailures(), 'Starting a flow holds the scope lock and applies the pending reset.');

        $next = $this->library->materialize(new FlowId($this->latestFlowId()));
        $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $this->wrong($next->reveal())));

        self::assertSame([4, 2], $this->scopeFailures(), 'The reset covers the failures up to the reservation only; the one after stays counted.');

        $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $this->wrong($next->reveal())));
        self::assertSame([5, 2], $this->scopeFailures(), 'Applying the reset again changes nothing.');
    }

    private function windowStart(): ?string
    {
        $value = $this->scopeRow()['failure_window_started_at'];

        return is_string($value) ? $value : null;
    }

    /**
     * A failure at T0, a reservation, another failure at T1, the consumption committed, the reset applied at T2:
     * the failure after the reservation stays counted and the window restarts at T2 (not T0), applied once.
     */
    public function testThePendingResetRestartsTheWindowAtTheApplicationWhenAFailureRemains(): void
    {
        $service = $this->build([Policies::email(budget: 3)], pdo: $this->libraryPdo, reservationSeconds: 3600);
        $issued = $this->issued();
        $good = $issued->reveal();
        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $this->wrong($good)));
        self::assertSame('2026-06-01 10:00:00.000000', $this->windowStart());

        $reservation = $service->verify($this->actor(), $this->email(), $good, mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);
        $this->clock->advance('+5 minutes');
        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $good));
        $this->finalizeInTransaction($reservation);
        $this->pdo->commit();
        self::assertSame([2, 0], $this->scopeFailures());

        $this->clock->advance('+3 minutes');
        $view = $service->inspect($this->actor(), $this->email());
        self::assertFalse($view->exhausted);
        self::assertSame([2, 0], $this->scopeFailures(), 'Reading the view writes nothing.');
        self::assertSame('2026-06-01 10:00:00.000000', $this->windowStart());

        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email()));
        self::assertSame([2, 1], $this->scopeFailures());
        self::assertSame('2026-06-01 10:08:00.000000', $this->windowStart(), 'A failure remains after the mark: the window restarts at the application.');

        $this->clock->advance('+1 minute');
        $next = $service->materialize(new FlowId($this->latestFlowId()));
        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $this->wrong($next->reveal())));
        self::assertSame([3, 1], $this->scopeFailures());
        self::assertSame('2026-06-01 10:08:00.000000', $this->windowStart(), 'The window is not restarted again.');
        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $this->wrong($next->reveal())));
        self::assertSame([4, 1], $this->scopeFailures());

        $exception = null;

        try {
            $service->verify($this->actor(), $this->email(), $this->wrong($next->reveal()));
        } catch (VerificationBudgetExhaustedException $exception) {
        }

        self::assertInstanceOf(VerificationBudgetExhaustedException::class, $exception);
        self::assertSame(3540, $exception->retryAfterSeconds, 'The exhaustion lasts until T2 plus the window, not T0 plus the window.');
    }

    public function testThePendingResetClearsTheWindowWhenNoFailureRemains(): void
    {
        $service = $this->build([Policies::email(budget: 3)], pdo: $this->libraryPdo);
        $issued = $this->issued();
        $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())));
        $reservation = $service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);
        $this->finalizeInTransaction($reservation);
        $this->pdo->commit();
        self::assertSame('2026-06-01 10:00:00.000000', $this->windowStart());

        $this->clock->advance('+2 minutes');
        self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email()));

        self::assertSame([1, 1], $this->scopeFailures());
        self::assertNull($this->windowStart(), 'Nothing remains after the mark: the window is cleared.');
    }

    public function testARollbackAndReleaseLeaveTheBudgetUntouched(): void
    {
        $issued = $this->issued();
        $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())));
        $reservation = $this->library->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);

        $this->finalizeInTransaction($reservation);
        $this->pdo->rollBack();
        self::assertTrue($this->library->releaseConsumption($reservation));

        self::assertSame([1, 0], $this->scopeFailures());

        $this->library->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())));
        self::assertSame([2, 0], $this->scopeFailures(), 'Nothing was reset by a flow that never committed its consumption.');
    }

    public function testAnImmediateSuccessAfterAnAppliedResetStillResetsTheBudget(): void
    {
        $issued = $this->issued();
        $this->thrown(fn() => $this->library->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())));
        $reservation = $this->library->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);
        $this->finalizeInTransaction($reservation);
        $this->pdo->commit();
        $this->clock->advance('+2 minutes');
        $this->library->startFlow($this->actor(), $this->email());
        $next = $this->library->materialize(new FlowId($this->latestFlowId()));

        $this->library->verify($this->actor(), $this->email(), $next->reveal());

        self::assertSame([1, 1], $this->scopeFailures());
    }

    // ---- (g) neutrality and the cache ---------------------------------------------------------------------------------

    public function testAReservedFlowIsShownLikeAnActiveOne(): void
    {
        $issued = $this->issued();
        $active = $this->service->inspect($this->actor(), $this->email());

        $this->library->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        $reserved = $this->service->inspect($this->actor(), $this->email());

        self::assertCount(1, $active->liveFlows);
        self::assertEquals($active->liveFlows, $reserved->liveFlows, 'Nothing in the view tells a reserved flow from an active one.');
        self::assertSame($active->exhausted, $reserved->exhausted);
    }

    public function testAnEndedReservationIsNotShownAsLive(): void
    {
        $this->reserved();
        $this->clock->advance('+2 minutes');

        self::assertSame([], $this->service->inspect($this->actor(), $this->email())->liveFlows);
    }

    public function testTheHandleDropsTheCacheOnlyWhenTheConsumerCallsItAfterItsCommit(): void
    {
        $cache = new RecordingCache();
        $consumer = $this->build(cache: $cache);
        [$reservation] = $this->reserved();

        $this->pdo->beginTransaction();
        $handle = $consumer->finalizeConsumption($reservation);
        $this->pdo->commit();

        self::assertSame([], $cache->dropped, 'The library does not drop the cache on its own: it cannot know the commit.');

        $handle->invalidate();
        self::assertSame([$this->actor()->canonical()], $cache->dropped);
    }

    public function testAFailingCacheNeverFailsTheHandleButIsStillAsked(): void
    {
        $cache = new RecordingCache(failing: true);
        $consumer = $this->build(cache: $cache);
        [$reservation] = $this->reserved();

        $this->pdo->beginTransaction();
        $handle = $consumer->finalizeConsumption($reservation);
        $this->pdo->commit();

        $handle->invalidate();
        self::assertSame([$this->actor()->canonical()], $cache->dropped, 'The drop was attempted and its failure swallowed.');
    }

    public function testTheHandleWithoutACacheIsSafeToCallAndRepeat(): void
    {
        [$reservation] = $this->reserved();

        $this->pdo->beginTransaction();
        $handle = $this->service->finalizeConsumption($reservation);
        $this->pdo->commit();

        $handle->invalidate();
        $handle->invalidate();
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
    }

    private function countLive(): int
    {
        return count($this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `active_slot` IS NOT NULL'));
    }

    private function latestFlowId(): int
    {
        $rows = $this->rows('SELECT MAX(`id`) AS `id` FROM `' . Tables::LEDGER . '`');

        return $this->intCol($rows[0], 'id');
    }
}
