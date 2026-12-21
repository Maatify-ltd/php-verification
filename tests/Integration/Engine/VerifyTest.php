<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\VerificationAttemptsExhaustedException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Exception\VerificationCodeExpiredException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * `verify` in `ImmediateConsume` mode: one transaction under the scope lock, the guess budget, and the
 * failure table of design 3.7.
 */
final class VerifyTest extends EngineTestCase
{
    private function failures(): int
    {
        return $this->intCol($this->scopeRow(), 'failure_total') - $this->intCol($this->scopeRow(), 'failure_base');
    }

    public function testACorrectCodeConsumesTheFlowAndResetsTheBudgetInTheSameTransaction(): void
    {
        $issued = $this->issued();

        $success = $this->service->verify($this->actor(), $this->email(), $issued->reveal());

        self::assertSame($issued->flowId->value, $success->flowId->value);
        self::assertFalse($success->isReserved(), 'ImmediateConsume never reserves.');

        $flow = $this->flowRow($issued->flowId);
        self::assertSame('consumed', $flow['state']);
        self::assertNull($flow['active_slot'], 'A consumed flow frees the live slot.');
        self::assertNotNull($flow['ended_at']);
    }

    public function testAWrongCodeIsRefusedAndStillChargedBecauseTheCountSurvivesTheThrownFailure(): void
    {
        $issued = $this->issued();

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal()))),
        );

        self::assertSame(1, $this->intCol($this->flowRow($issued->flowId), 'flow_attempts'));
        self::assertSame(1, $this->intCol($this->scopeRow(), 'failure_total'));
        self::assertSame(0, $this->intCol($this->scopeRow(), 'failure_base'));
        self::assertSame('2026-06-01 10:00:00.000000', $this->scopeRow()['failure_window_started_at'], 'A failure starts the window.');
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId), 'One failure does not end the flow.');
    }

    public function testASuccessAfterFailuresResetsTheBudgetAndConsumesTheFlow(): void
    {
        $issued = $this->issued();
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())));
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())));
        self::assertSame(2, $this->failures());

        $this->service->verify($this->actor(), $this->email(), $issued->reveal());

        self::assertSame(0, $this->failures(), 'The success reset the budget.');
        self::assertSame($this->intCol($this->scopeRow(), 'failure_total'), $this->intCol($this->scopeRow(), 'failure_base'));
        self::assertNull($this->scopeRow()['failure_window_started_at'], 'A success does not leave a window running.');
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
    }

    public function testACodeCannotBeUsedTwice(): void
    {
        $issued = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $issued->reveal());

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())),
        );
        self::assertSame(1, $this->failures(), 'Replaying a used code is a charged failure.');
    }

    public function testTheFlowEndsExhaustedAtItsAttemptLimitAndLaterAttemptsHaveNothingToCompare(): void
    {
        $issued = $this->issued();
        $wrong = $this->wrong($issued->reveal());

        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong)));
        }

        self::assertSame(FlowStateEnum::Exhausted, $this->stateOf($issued->flowId));
        self::assertNull($this->flowRow($issued->flowId)['active_slot']);
        self::assertSame(3, $this->intCol($this->flowRow($issued->flowId), 'flow_attempts'));

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())),
            'Even the right code is refused once the flow is exhausted.',
        );
        self::assertSame(
            VerificationAttemptsExhaustedException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal(), $issued->flowId)),
            'Naming the exhausted flow reports why.',
        );
    }

    public function testTheBudgetIsSharedAcrossFlowsAndRefusesBeforeComparingAnything(): void
    {
        $first = $this->issued();
        $wrong = $this->wrong($first->reveal());
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong));
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong));

        $this->clock->advance('+60 seconds');
        $second = $this->issued();
        $wrong2 = $this->wrong($second->reveal());
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong2));
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong2));
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong2));

        self::assertSame(5, $this->failures(), 'Five failures across two flows used the whole budget of five.');
        $attemptsBefore = $this->intCol($this->flowRow($second->flowId), 'flow_attempts');

        try {
            $this->service->verify($this->actor(), $this->email(), $second->reveal());
            self::fail('An exhausted budget must refuse even the correct code.');
        } catch (VerificationBudgetExhaustedException $exception) {
            self::assertSame(3600 - 60, $exception->retryAfterSeconds, 'The wait is what remains of the window that began at the first failure.');
        }

        self::assertSame(5, $this->failures(), 'A budget refusal charges nothing.');
        self::assertSame($attemptsBefore, $this->intCol($this->flowRow($second->flowId), 'flow_attempts'));
        self::assertSame(FlowStateEnum::Exhausted, $this->stateOf($second->flowId), 'The flow had already used its three attempts.');
    }

    public function testTheBudgetWindowEndsAndThenTheCountStartsAgain(): void
    {
        $issued = $this->issued();
        $wrong = $this->wrong($issued->reveal());

        for ($i = 0; $i < 3; ++$i) {
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong));
        }

        $this->clock->advance('+60 seconds');
        $fresh = $this->issued();
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($fresh->reveal())));
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($fresh->reveal())));
        self::assertSame(VerificationBudgetExhaustedException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $fresh->reveal())));

        $this->clock->advance('+3600 seconds');
        $third = $this->issued();

        self::assertSame($third->flowId->value, $this->service->verify($this->actor(), $this->email(), $third->reveal())->flowId->value);
    }

    public function testAnExpiredFlowIsEndedAndTheFailureIsCharged(): void
    {
        $issued = $this->issued();
        $this->clock->advance('+10 minutes');

        self::assertSame(
            VerificationCodeExpiredException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())),
        );

        self::assertSame(FlowStateEnum::Expired, $this->stateOf($issued->flowId));
        self::assertSame(1, $this->failures());
    }

    public function testWithNoLiveFlowTheAttemptIsChargedLikeAWrongCode(): void
    {
        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), '123456')),
        );

        self::assertSame(1, $this->failures(), 'A guess at an actor with no flow still costs the shared budget.');
        self::assertSame(0, $this->countRows(Tables::LEDGER));
    }

    public function testAFlowWithoutACodeYetChargesLikeAWrongCodeAndRevealsNothingElse(): void
    {
        $flow = $this->started();

        $class = $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), '123456'));

        self::assertSame(InvalidVerificationCodeException::class, $class, 'Same refusal as a wrong code.');
        self::assertSame(1, $this->intCol($this->flowRow($flow), 'flow_attempts'), 'Same attempt charge as a wrong code.');
        self::assertSame(1, $this->failures());
        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow));
    }

    public function testNamingAFlowOfAnotherScopeOrAnEndedFlowIsRefusedAsInvalid(): void
    {
        $mine = $this->issued('1');
        $other = $this->issued('2');

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor('1'), $this->email(), $other->reveal(), $other->flowId)),
        );
        self::assertSame(FlowStateEnum::Active, $this->stateOf($other->flowId), 'Another scope\'s flow is untouched.');

        $this->service->verify($this->actor('1'), $this->email(), $mine->reveal());
        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor('1'), $this->email(), $mine->reveal(), $mine->flowId)),
        );
    }

    /**
     * Lock order: only rows of the scope being locked are locked. Naming a flow of another scope must not wait
     * for (or take) that flow's row lock, or a caller-chosen flow id could force a lock out of order.
     */
    public function testNamingAFlowOfAnotherScopeNeverLocksThatFlow(): void
    {
        $mine = $this->issued('1');
        $other = $this->issued('2');

        $holder = $this->holdScopeLocks();
        $holder->rollBack();
        $holder->beginTransaction();
        $locked = $holder->query('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $other->flowId->value . ' FOR UPDATE');
        self::assertNotFalse($locked);
        $locked->fetchAll();

        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor('1'), $this->email(), $mine->reveal(), $other->flowId)),
            'The refusal must come without waiting for the other scope\'s flow row.',
        );

        $holder->rollBack();
    }

    /**
     * The fingerprint binds the flow: a fingerprint row moved to another flow no longer matches the raw code.
     */
    public function testAFingerprintMovedToAnotherFlowDoesNotMatch(): void
    {
        $first = $this->issued();
        $this->clock->advance('+60 seconds');
        $second = $this->issued();

        $this->pdo->exec(
            'UPDATE `' . Tables::CODES . '` SET `fingerprint` = (SELECT f FROM (SELECT `fingerprint` AS f FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $first->flowId->value . ') t) '
            . 'WHERE `flow_id` = ' . $second->flowId->value,
        );

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $first->reveal())),
        );
    }

    public function testAnOldKeyVersionStillVerifiesAfterRotationAndAMissingOneRollsBackWithoutCharging(): void
    {
        $keys = new StaticKeys([1 => str_repeat('a', 32), 2 => str_repeat('b', 32)], 1);
        $issued = $this->build(keys: $keys)->issue($this->actor(), $this->email());
        self::assertInstanceOf(\Maatify\Verification\DTO\IssuedDTO::class, $issued);
        $raw = $issued->code->reveal();

        $rotated = $this->build(keys: $keys->withCurrent(2));
        $withoutOldKey = $this->build(keys: new StaticKeys([2 => str_repeat('b', 32)], 2));

        self::assertSame(
            VerificationKeyUnavailableException::class,
            $this->thrown(fn() => $withoutOldKey->verify($this->actor(), $this->email(), $raw)),
        );
        self::assertSame(0, $this->intCol($this->scopeRow(), 'failure_total'), 'A missing key charges nothing.');
        self::assertSame(0, $this->intCol($this->flowRow($issued->code->flowId), 'flow_attempts'));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->code->flowId), 'The flow is not consumed or ended.');

        self::assertSame($issued->code->flowId->value, $rotated->verify($this->actor(), $this->email(), $raw)->flowId->value);
    }

    public function testAMissingKeyOnTheNoFlowPathAlsoChargesNothing(): void
    {
        $broken = $this->build(keys: new StaticKeys([], 1));

        self::assertSame(VerificationKeyUnavailableException::class, $this->thrown(fn() => $broken->verify($this->actor(), $this->email(), '123456')));
        self::assertSame(0, $this->countRows(Tables::SCOPES), 'The rollback undoes even the creation of the scope row.');
    }

    public function testAFlowBeingConsumedElsewhereIsRefusedNeutrallyAndChargedWithoutBeingTouched(): void
    {
        $issued = $this->issued();
        $this->pdo->exec(
            "UPDATE `" . Tables::LEDGER . "` SET `state` = 'consuming', `consume_token` = 'tok', "
            . "`consume_until` = '2026-06-01 10:05:00.000000', `budget_mark` = 0 WHERE `id` = " . $issued->flowId->value,
        );

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())),
        );

        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($issued->flowId), 'A reserved flow is never consumed a second time.');
        self::assertSame(1, $this->failures());
    }

    public function testVerifyRefusesAnOpenTransactionAndAnUnregisteredPolicyWithoutWriting(): void
    {
        $issued = $this->issued();
        $this->pdo->beginTransaction();

        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())));
        $this->pdo->rollBack();

        self::assertSame(
            PolicyNotRegisteredException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), new VerificationPurpose('nope'), '123456')),
        );
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId));
        self::assertSame(0, $this->failures());
    }

    public function testALockTimeoutRollsBackEverythingAndChargesNothing(): void
    {
        $issued = $this->issued();
        $holder = $this->holdScopeLocks();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        self::assertSame(
            VerificationInfrastructureException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal()))),
        );

        $holder->rollBack();
        self::assertSame(0, $this->failures(), 'An infrastructure failure is not a failed guess.');
        self::assertSame(0, $this->intCol($this->flowRow($issued->flowId), 'flow_attempts'));
    }

    public function testNothingCarriesTheRawCodeIntoAnException(): void
    {
        $issued = $this->issued();
        $raw = $issued->reveal();
        $wrong = $this->wrong($raw);

        try {
            $this->service->verify($this->actor(), $this->email(), $wrong);
            self::fail('A wrong code must be refused.');
        } catch (InvalidVerificationCodeException $exception) {
            self::assertStringNotContainsString($wrong, $exception->getMessage());
            self::assertStringNotContainsString($raw, $exception->getMessage());
            self::assertStringNotContainsString($wrong, $exception->getTraceAsString());
            self::assertStringNotContainsString($raw, $exception->getTraceAsString());
        }
    }

    public function testFlowIdValueObjectIsUsedAsGiven(): void
    {
        $issued = $this->issued();

        self::assertSame(
            $issued->flowId->value,
            $this->service->verify($this->actor(), $this->email(), $issued->reveal(), new FlowId($issued->flowId->value))->flowId->value,
        );
    }
}
