<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\FlowState;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\ReservationSupersededException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Persistence\Tables;
use Maatify\Verification\Tests\Support\MutableClock;
use RuntimeException;

/**
 * The concurrency matrix of design 3.8 for every pair that does not involve a reservation, with real
 * connections: each racing operation runs in its own PHP process on its own database connection, and all are
 * released together by a ready/go handshake once every one is connected. Outcomes that depend on the order the database picked are asserted as invariants that
 * must hold for every order, never as one expected order.
 */
final class ConcurrencyTest extends EngineTestCase
{
    private const string CLOCK = '2026-06-01 10:00:00';

    /**
     * @param list<array<string, mixed>> $jobs
     *
     * @return list<array<string, int|string>> One verdict per job, in job order.
     */
    private function race(array $jobs): array
    {
        $gate = $this->openGate();
        $running = [];

        try {
            foreach ($jobs as $job) {
                $job['gate'] = $gate;
                $job['clock'] ??= self::CLOCK;
                $running[] = $this->spawn($job);
            }

            $this->release($gate, count($jobs));

            return array_map($this->finish(...), $running);
        } finally {
            $this->closeGate($gate);
        }
    }

    private function openGate(): string
    {
        $gate = sys_get_temp_dir() . '/verification-race-' . bin2hex(random_bytes(8));
        mkdir($gate);

        return $gate;
    }

    /** Waits (bounded) until `$count` children are connected and ready, then lets them all go. */
    private function release(string $gate, int $count): void
    {
        $deadline = microtime(true) + 30;

        while (count(glob($gate . '/ready-*') ?: []) < $count) {
            self::assertLessThan($deadline, microtime(true), 'Not every racing process connected in time.');
            usleep(1_000);
        }

        touch($gate . '/go');
    }

    private function closeGate(string $gate): void
    {
        array_map(unlink(...), glob($gate . '/*') ?: []);
        rmdir($gate);
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    private function spawn(array $job): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/engine-child.php', json_encode($job, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        $stdout = self::pipe($pipes, 1);
        $stderr = self::pipe($pipes, 2);

        if (!is_resource($process) || !is_resource($stdout) || !is_resource($stderr)) {
            throw new RuntimeException('Cannot start a racing process.');
        }

        return ['process' => $process, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private static function pipe(mixed $pipes, int $index): mixed
    {
        return is_array($pipes) ? ($pipes[$index] ?? null) : null;
    }

    /**
     * @param array{process: resource, stdout: resource, stderr: resource} $running
     *
     * @return array<string, int|string>
     */
    private function finish(array $running): array
    {
        $out = (string) stream_get_contents($running['stdout']);
        $err = (string) stream_get_contents($running['stderr']);
        $status = proc_close($running['process']);

        self::assertSame(0, $status, 'A racing process failed: ' . $err . $out);

        $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $verdict = [];

        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            self::assertTrue(is_string($value) || is_int($value), 'Verdict field ' . $key . ' is neither text nor a number.');
            $verdict[$key] = $value;
        }

        return $verdict;
    }

    /**
     * @param list<array<string, int|string>> $verdicts
     *
     * @return array<string, int> How many verdicts carry each result (or error class).
     */
    private function tally(array $verdicts): array
    {
        $tally = [];

        foreach ($verdicts as $verdict) {
            $key = $verdict['result'] === 'error' ? (string) $verdict['class'] : (string) $verdict['result'];
            $tally[$key] = ($tally[$key] ?? 0) + 1;
        }

        ksort($tally);

        return $tally;
    }

    private function liveFlows(): int
    {
        return count($this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `active_slot` IS NOT NULL'));
    }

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
        self::assertSame(FlowState::Consumed, $this->stateOf($issued->flowId));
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
            self::assertSame($verified ? FlowState::Consumed : FlowState::Released, $state);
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
                self::assertSame(FlowState::Consumed, $this->stateOf($old->flowId), 'Verify went first and consumed the old code.');
                self::assertSame(0, $count, 'A success resets the budget.');
                self::assertSame(0, $this->intCol($this->flowRow((int) $newFlow), 'flow_attempts'));
            } else {
                ++$supersededFirst;
                self::assertSame(InvalidVerificationCodeException::class, $verdicts[1]['class'] ?? null);
                self::assertSame(FlowState::Superseded, $this->stateOf($old->flowId), 'The issue went first: the old code can no longer be accepted.');
                self::assertSame(1, $count, 'The late verification is charged exactly once.');
                self::assertSame(1, $this->intCol($this->flowRow((int) $newFlow), 'flow_attempts'), 'The wrong attempt landed on the new flow, not the old one.');
            }

            self::assertSame(FlowState::Active, $this->stateOf((int) $newFlow));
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
            self::assertSame(FlowState::Superseded, $this->stateOf($flow), 'The replaced flow is superseded in every order.');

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
        self::assertSame(FlowState::Consumed, $this->stateOf($issued->flowId));
    }
}
