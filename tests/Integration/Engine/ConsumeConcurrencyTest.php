<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\ConsumptionNotReservedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\DTO\IssuedDTO;

/**
 * The pairs of design 3.8 and gate G5 item (d) that involve a reserved flow, each a real process on its own
 * connection released together by a handshake. Which operation the database serves first is not controlled, so
 * every test asserts the outcomes that are legal for either order and that the final row agrees with what each
 * caller was told.
 */
final class ConsumeConcurrencyTest extends RaceTestCase
{
    private const int ROUNDS = 6;

    /**
     * Issues and reserves a flow of its own actor, returning the job fields that name the reservation.
     *
     * @return array{flow: int, token: string, until: string, code: string}
     */
    private function reservedFor(string $actor): array
    {
        $issued = $this->service->issue($this->actor($actor), $this->email());
        self::assertInstanceOf(IssuedDTO::class, $issued);

        $success = $this->service->verify($this->actor($actor), $this->email(), $issued->code->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        $reservation = $success->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);

        return [
            'flow' => $reservation->flowId->value,
            'token' => $reservation->token(),
            'until' => $reservation->consumeUntil->format('Y-m-d H:i:s.u'),
            'code' => $issued->code->reveal(),
        ];
    }

    /**
     * @param array{flow: int, token: string, until: string, code: string} $reservation
     *
     * @return array<string, mixed>
     */
    private function job(string $op, string $actor, array $reservation, string $clock = self::CLOCK): array
    {
        return ['op' => $op, 'actor' => $actor, 'clock' => $clock] + $reservation;
    }

    /** finalize x release of the same reservation: exactly one of the two outcomes, never a revived consumed flow. */
    public function testFinalizeAndReleaseRacingNeverRestoreAConsumedFlow(): void
    {
        $outcomes = ['consumed' => 0, 'restored' => 0];

        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'fr' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('finalize', $actor, $reservation),
                $this->job('release_consume', $actor, $reservation),
            ]);
            $state = $this->stateOf($reservation['flow']);

            if ($verdicts[0]['result'] === 'finalized') {
                self::assertSame('not_restored', $verdicts[1]['result'], 'A consumed flow is never restored (round ' . $round . ').');
                self::assertSame(FlowStateEnum::Consumed, $state);
                ++$outcomes['consumed'];

                continue;
            }

            self::assertSame(ConsumptionNotReservedException::class, $verdicts[0]['class'], 'The loser fails closed.');
            self::assertSame('restored', $verdicts[1]['result']);
            self::assertSame(FlowStateEnum::Active, $state);
            self::assertNotNull($this->flowRow($reservation['flow'])['active_slot'], 'A restored flow keeps its slot.');
            ++$outcomes['restored'];
        }

        self::assertSame(self::ROUNDS, array_sum($outcomes));
    }

    /** finalize x invalidateAllFor: the flow ends consumed or invalidated, and the two callers agree on which. */
    public function testFinalizeAndInvalidationRacingAgreeOnTheFinalState(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'fi' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('finalize', $actor, $reservation),
                ['op' => 'invalidate', 'actor' => $actor, 'clock' => self::CLOCK],
            ]);
            $state = $this->stateOf($reservation['flow']);

            if ($verdicts[0]['result'] === 'finalized') {
                self::assertSame(FlowStateEnum::Consumed, $state, 'An invalidation never undoes a committed consumption (round ' . $round . ').');
                self::assertSame(0, $verdicts[1]['count']);

                continue;
            }

            self::assertSame(ConsumptionNotReservedException::class, $verdicts[0]['class']);
            self::assertSame(FlowStateEnum::Invalidated, $state);
            self::assertSame(1, $verdicts[1]['count']);
        }
    }

    /** finalize x a start that ends the reservation: consumed exactly when the finalize says so, never both. */
    public function testFinalizeAndTheEndOfTheReservationNeverBothWin(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'fs' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('finalize', $actor, $reservation, '2026-06-01 10:00:10'),
                $this->job('start', $actor, $reservation, '2026-06-01 10:00:45'),
            ]);
            $state = $this->stateOf($reservation['flow']);

            if ($verdicts[0]['result'] === 'finalized') {
                self::assertSame(FlowStateEnum::Consumed, $state, 'Round ' . $round);

                continue;
            }

            self::assertSame(ConsumptionNotReservedException::class, $verdicts[0]['class']);
            self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $state, 'Round ' . $round);
            self::assertNull($this->flowRow($reservation['flow'])['active_slot']);
        }
    }

    /** Two verifications of the same correct code in TransactionalConsume: exactly one reservation. */
    public function testTwoReservationsOfTheSameCodeNeverBothSucceed(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'rr' . $round;
            $issued = $this->service->issue($this->actor($actor), $this->email());
            self::assertInstanceOf(IssuedDTO::class, $issued);
            $code = $issued->code->reveal();

            $verdicts = $this->race(array_fill(0, 2, ['op' => 'reserve', 'actor' => $actor, 'code' => $code]));

            self::assertSame(['InvalidVerificationCodeException' => 1, 'reserved' => 1], $this->normalized($this->tally($verdicts)), 'Round ' . $round);
            self::assertSame(FlowStateEnum::Consuming, $this->stateOf($issued->code->flowId));
            self::assertSame(
                1,
                $this->intCol($this->scopeRow($actor), 'failure_total'),
                'The refused second attempt is charged once; the reserved one never is.',
            );
        }
    }

    /** release x a second reservation: the flow is reserved again or active, and the answers agree with the row. */
    public function testReleaseAndANewReservationAgreeOnTheFinalState(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'rn' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('release_consume', $actor, $reservation),
                ['op' => 'reserve', 'actor' => $actor, 'code' => $reservation['code']],
            ]);
            $state = $this->stateOf($reservation['flow']);

            self::assertSame('restored', $verdicts[0]['result'], 'Nothing holds the row: the release succeeds (round ' . $round . ').');

            if ($verdicts[1]['result'] === 'reserved') {
                self::assertSame(FlowStateEnum::Consuming, $state);
                self::assertNotSame($reservation['token'], $verdicts[1]['token']);

                continue;
            }

            self::assertSame(InvalidVerificationCodeException::class, $verdicts[1]['class']);
            self::assertSame(FlowStateEnum::Active, $state);
        }
    }

    /** release x invalidateAllFor: the flow always ends invalidated, whichever goes first, and is never active again. */
    public function testReleaseAndInvalidationRacingNeverLeaveTheFlowActive(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'ri' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('release_consume', $actor, $reservation),
                ['op' => 'invalidate', 'actor' => $actor, 'clock' => self::CLOCK],
            ]);

            self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($reservation['flow']), 'Round ' . $round);
            self::assertSame(1, $verdicts[1]['count'], 'Either a reserved or a restored flow is live and is invalidated.');
            self::assertNull($this->flowRow($reservation['flow'])['active_slot']);
        }
    }

    /** finalize x a verification of the same code: the flow is consumed once and the second attempt never succeeds. */
    public function testFinalizeAndAnotherVerificationOfTheSameCodeConsumeOnlyOnce(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'fv' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('finalize', $actor, $reservation),
                ['op' => 'verify', 'actor' => $actor, 'clock' => self::CLOCK, 'code' => $reservation['code']],
            ]);

            self::assertSame('finalized', $verdicts[0]['result'], 'Round ' . $round);
            self::assertSame(InvalidVerificationCodeException::class, $verdicts[1]['class'], 'The code is spent or reserved: never accepted twice.');
            self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation['flow']));
            self::assertSame(1, $this->intCol($this->scopeRow($actor), 'failure_total'), 'The refused attempt is charged once.');
        }
    }

    /** finalize x the purge, whose clock is past the reservation: consumed or unconfirmed, consistent with the answer. */
    public function testFinalizeAndThePurgeNeverBothWin(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'fp' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('finalize', $actor, $reservation, '2026-06-01 10:00:10'),
                ['op' => 'purge', 'actor' => $actor, 'clock' => '2026-06-01 10:00:45', 'retention' => 86400],
            ]);
            $state = $this->stateOf($reservation['flow']);

            if ($verdicts[0]['result'] === 'finalized') {
                self::assertSame(FlowStateEnum::Consumed, $state, 'Round ' . $round);

                continue;
            }

            self::assertSame(ConsumptionNotReservedException::class, $verdicts[0]['class']);
            self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $state);
        }
    }

    /** finalize x eraseActor: the flow is erased or consumed, never half of each, and the answers agree. */
    public function testFinalizeAndErasureNeverLeaveAnOrphan(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $actor = 'fe' . $round;
            $reservation = $this->reservedFor($actor);
            $verdicts = $this->race([
                $this->job('finalize', $actor, $reservation),
                ['op' => 'erase', 'actor' => $actor, 'clock' => self::CLOCK],
            ]);
            $rows = $this->rows('SELECT `state` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $reservation['flow']);

            if ($verdicts[0]['result'] === 'finalized') {
                self::assertContains($verdicts[1]['result'], ['erased', 'incomplete']);
                self::assertSame($verdicts[1]['result'] === 'erased' ? 0 : 1, count($rows), 'Round ' . $round);

                continue;
            }

            self::assertSame(ConsumptionNotReservedException::class, $verdicts[0]['class']);
            self::assertSame('erased', $verdicts[1]['result']);
            self::assertSame([], $rows);
        }

        self::assertSame(0, count($this->rows(
            'SELECT c.`id` FROM `' . Tables::CODES . '` c LEFT JOIN `' . Tables::LEDGER . '` l ON l.`id` = c.`flow_id` WHERE l.`id` IS NULL',
        )), 'No stored code outlives its flow.');
    }

    /**
     * @param array<string, int> $tally
     *
     * @return array<string, int>
     */
    private function normalized(array $tally): array
    {
        $normalized = [];

        foreach ($tally as $key => $count) {
            $normalized[str_contains($key, '\\') ? substr($key, (int) strrpos($key, '\\') + 1) : $key] = $count;
        }

        ksort($normalized);

        return $normalized;
    }
}
