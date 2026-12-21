<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\ReservationSupersededException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Support\MutableClock;

/**
 * The concurrency matrix of design 3.8 for every pair that does not involve a reservation, with real
 * connections: each racing operation runs in its own PHP process on its own database connection, and all are
 * released together by a ready/go handshake once every one is connected. Outcomes that depend on the order the database picked are asserted as invariants that
 * must hold for every order, never as one expected order.
 */
final class ConcurrencyTest extends RaceTestCase
{
    /** Issue x Issue: with the same instant only one flow is created; every other call meets its cooldown. */
    public function testSixSimultaneousIssuesCreateExactlyOneFlowAndOneCode(): void
    {
        $verdicts = $this->race(array_fill(0, 6, ['op' => 'issue', 'actor' => '42']));

        self::assertSame(['cooldown' => 5, 'issued' => 1], $this->tally($verdicts));
        self::assertSame(1, $this->countRows(Tables::LEDGER));
        self::assertSame(1, $this->countRows(Tables::CODES));
        self::assertSame(1, $this->liveFlows());
    }

    /**
     * Issue x Issue at different instants, in whatever order the database serializes them: never more than one
     * live flow, and of all the codes handed out at most one can still be verified.
     */
    public function testRacingIssuesAtDifferentInstantsNeverLeaveTwoVerifiableCodes(): void
    {
        $jobs = [];

        foreach ([0, 400, 800, 1200, 1600, 2000] as $offset) {
            $jobs[] = ['op' => 'issue', 'actor' => '42', 'clock' => gmdate('Y-m-d H:i:s', (int) strtotime(self::CLOCK . ' UTC') + $offset)];
        }

        $verdicts = $this->race($jobs);

        self::assertLessThanOrEqual(1, $this->liveFlows(), 'The slot admits one live flow.');

        $live = $this->rows('SELECT `id`, `created_at` FROM `' . Tables::LEDGER . '` WHERE `active_slot` IS NOT NULL');
        $this->clock = MutableClock::at(isset($live[0]) ? ($this->strCol($live[0], 'created_at') ?? self::CLOCK) : self::CLOCK);
        $this->clock->advance('+1 second');
        $service = $this->build();

        $verifiable = 0;

        foreach ($verdicts as $verdict) {
            if ($verdict['result'] !== 'issued') {
                continue;
            }

            try {
                $service->verify($this->actor(), $this->email(), (string) $verdict['code']);
                ++$verifiable;
            } catch (InvalidVerificationCodeException|VerificationBudgetExhaustedException) {
            }
        }

        self::assertLessThanOrEqual(1, $verifiable, 'Of all the issued codes at most the live flow\'s code verifies.');
    }

    /** Verify x Verify (correct code): the code is consumed once; every other attempt is a charged refusal. */
    public function testSixSimultaneousVerificationsOfOneCodeConsumeItExactlyOnce(): void
    {
        $issued = $this->issued();
        $verdicts = $this->race(array_fill(0, 6, ['op' => 'verify', 'actor' => '42', 'code' => $issued->reveal()]));

        self::assertSame([InvalidVerificationCodeException::class => 5, 'verified' => 1], $this->tally($verdicts));
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
        self::assertSame(
            5,
            $this->intCol($this->scopeRow(), 'failure_total') - $this->intCol($this->scopeRow(), 'failure_base'),
            'The winner locked first and reset the budget; the five losers came after it and were each charged.',
        );
    }

    /**
     * Verify x Verify (wrong code): the guess budget is a hard bound under concurrency: eight racing guesses
     * charge exactly the budget (five) and the rest are refused without being compared.
     */
    public function testEightSimultaneousWrongGuessesNeverExceedTheBudget(): void
    {
        $issued = $this->issued();
        $wrong = $this->wrong($issued->reveal());
        $verdicts = $this->race(array_fill(0, 8, ['op' => 'verify', 'actor' => '42', 'code' => $wrong]));

        self::assertSame(
            [InvalidVerificationCodeException::class => 5, VerificationBudgetExhaustedException::class => 3],
            $this->tally($verdicts),
        );
        self::assertSame(5, $this->intCol($this->scopeRow(), 'failure_total'));
        self::assertLessThanOrEqual(3, $this->intCol($this->flowRow($issued->flowId), 'flow_attempts'));
    }

    /** Release x Verify: the code is consumed or released, never both, whichever the database serializes first. */
    public function testReleaseAndVerifyRacingNeverBothSucceed(): void
    {
        $outcomes = ['consumed' => 0, 'released' => 0];

        for ($round = 1; $round <= 5; ++$round) {
            $id = 'r' . $round;
            $issued = $this->issued($id);
            $verdicts = $this->race([
                ['op' => 'verify', 'actor' => $id, 'code' => $issued->reveal()],
                [
                    'op' => 'release',
                    'actor' => $id,
                    'flow' => $issued->flowId->value,
                    'code' => $issued->reveal(),
                    'fingerprint' => bin2hex($issued->fingerprint()),
                ],
            ]);

            $verified = $verdicts[0]['result'] === 'verified';
            $released = $verdicts[1]['result'] === 'released';

            self::assertNotSame($verified, $released, 'Exactly one of verify and release wins (round ' . $round . ').');

            $state = $this->stateOf($issued->flowId);
            self::assertSame($verified ? FlowStateEnum::Consumed : FlowStateEnum::Released, $state);
            ++$outcomes[$state->value];

            if (!$verified) {
                self::assertSame(InvalidVerificationCodeException::class, $verdicts[0]['class'] ?? null);
            }
        }

        self::assertSame(5, $outcomes['consumed'] + $outcomes['released']);
    }

    /**
     * Issue x Verify (design 3.8): the replacing issue and the verification of the code it replaces are serialized
     * by the scope lock. Whichever goes first, the old code is consumed XOR its flow superseded; a verification
     * that comes after the replacement meets the new flow, is charged exactly once and never consumes the old
     * one; exactly one flow is live at the end.
     */
    /**
     * Lock-presence evidence for the race below (F7-R1-04): that test checks the outcome invariants, which a missing
     * lock could also satisfy by luck of timing. Here another connection holds the scope row; `verify` and `issue`
     * must each wait for it (and, with a one-second wait limit, fail as infrastructure failures) instead of
     * deciding around the held scope.
     */
    public function testVerifyAndIssueBothWaitForTheScopeLock(): void
    {
        $code = $this->issued('7');
        $holder = $this->holdScopeLocks();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        self::assertSame(VerificationInfrastructureException::class, $this->thrown(fn() => $this->service->verify($this->actor('7'), $this->email(), $code->reveal())), 'verify must queue on the scope lock');
        self::assertSame(VerificationInfrastructureException::class, $this->thrown(fn() => $this->service->issue($this->actor('7'), $this->email())), 'issue must queue on the scope lock');

        $holder->rollBack();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');
        self::assertFalse($this->service->verify($this->actor('7'), $this->email(), $code->reveal())->isReserved(), 'Once the scope is free the same code still verifies.');
    }

    public function testIssueAndVerifyRacingNeverAcceptASupersededFlowAndChargeExactlyOnce(): void
    {
        $consumedFirst = 0;
        $supersededFirst = 0;

        for ($round = 1; $round <= 6; ++$round) {
            $id = 'iv' . $round;
            $old = $this->issued($id);
            $verdicts = $this->race([
                ['op' => 'issue', 'actor' => $id, 'clock' => '2026-06-01 10:02:00'],
                ['op' => 'verify', 'actor' => $id, 'code' => $old->reveal()],
            ]);

            self::assertSame('issued', $verdicts[0]['result'], 'The cooldown had passed, so the replacing issue succeeds in both orders (round ' . $round . ').');
            $newFlow = $verdicts[0]['flow'];
            self::assertNotSame($old->flowId->value, $newFlow);

            $verified = $verdicts[1]['result'] === 'verified';
            $count = $this->intCol($this->scopeRow($id), 'failure_total') - $this->intCol($this->scopeRow($id), 'failure_base');

            if ($verified) {
                ++$consumedFirst;
                self::assertSame(FlowStateEnum::Consumed, $this->stateOf($old->flowId), 'Verify went first and consumed the old code.');
                self::assertSame(0, $count, 'A success resets the budget.');
                self::assertSame(0, $this->intCol($this->flowRow((int) $newFlow), 'flow_attempts'));
            } else {
                ++$supersededFirst;
                self::assertSame(InvalidVerificationCodeException::class, $verdicts[1]['class'] ?? null);
                self::assertSame(FlowStateEnum::Superseded, $this->stateOf($old->flowId), 'The issue went first: the old code can no longer be accepted.');
                self::assertSame(1, $count, 'The late verification is charged exactly once.');
                self::assertSame(1, $this->intCol($this->flowRow((int) $newFlow), 'flow_attempts'), 'The wrong attempt landed on the new flow, not the old one.');
            }

            self::assertSame(FlowStateEnum::Active, $this->stateOf((int) $newFlow));
            $live = $this->rows('SELECT l.`id` FROM `' . Tables::LEDGER . '` l JOIN `' . Tables::SCOPES . "` s ON s.`id` = l.`scope_id` WHERE s.`actor_id` = '" . $id . "' AND l.`active_slot` IS NOT NULL");
            self::assertCount(1, $live, 'Exactly one flow is live (round ' . $round . ').');
        }

        self::assertSame(6, $consumedFirst + $supersededFirst);
    }

    /**
     * Materialize x Start: a flow replaced by a newer one ends superseded in every order, and a code that was
     * issued just before the replacement cannot be verified afterwards.
     */
    public function testMaterializeAndAReplacingStartRacingNeverLeaveAVerifiableCodeOnTheReplacedFlow(): void
    {
        for ($round = 1; $round <= 5; ++$round) {
            $id = 'm' . $round;
            $flow = $this->started($id);
            $verdicts = $this->race([
                ['op' => 'materialize', 'actor' => $id, 'flow' => $flow->value],
                ['op' => 'start', 'actor' => $id, 'clock' => '2026-06-01 10:01:01'],
            ]);

            self::assertSame('started', $verdicts[1]['result'], 'Round ' . $round . ': the replacing start went through.');
            self::assertSame(FlowStateEnum::Superseded, $this->stateOf($flow), 'The replaced flow is superseded in every order.');

            if ($verdicts[0]['result'] === 'materialized') {
                $this->clock = MutableClock::at('2026-06-01 10:01:02');
                self::assertSame(
                    InvalidVerificationCodeException::class,
                    $this->thrown(fn() => $this->build()->verify($this->actor($id), $this->email(), (string) $verdicts[0]['code'])),
                    'A code issued for a flow that was then replaced must not verify.',
                );
                $this->clock = MutableClock::at(self::CLOCK);
            } else {
                self::assertSame(ReservationSupersededException::class, $verdicts[0]['class']);
            }
        }
    }

    /**
     * The scope row is the single lock point: while another transaction holds it, an operation waits; it
     * completes once the lock is released, with the same result it would have had alone.
     */
    public function testAnOperationWaitsForTheScopeLockAndThenCompletesNormally(): void
    {
        $issued = $this->issued();
        $holder = $this->holdScopeLocks();

        $gate = $this->openGate();

        try {
            $running = $this->spawn([
                'op' => 'verify',
                'actor' => '42',
                'code' => $issued->reveal(),
                'clock' => self::CLOCK,
                'gate' => $gate,
            ]);

            // The child is connected and ready before it is released, so an operation that ignored the lock would
            // finish within milliseconds of the release; one second later it must still be waiting.
            $this->release($gate, 1);
            usleep(1_000_000);
            $status = proc_get_status($running['process']);
            self::assertTrue($status['running'], 'The operation must be blocked on the held scope lock.');

            $holder->commit();
            $verdict = $this->finish($running);
        } finally {
            $this->closeGate($gate);
        }

        self::assertSame('verified', $verdict['result']);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
    }
}
