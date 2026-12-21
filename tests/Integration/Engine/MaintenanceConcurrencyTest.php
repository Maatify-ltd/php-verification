<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\FlowInvalidatedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Repository\Pdo\Tables;

/**
 * The concurrency pairs of design 3.8 that involve invalidation, erasure or the purge, with real connections.
 * Outcomes that depend on the order the database picked are asserted as invariants that hold for every order.
 */
final class MaintenanceConcurrencyTest extends RaceTestCase
{
    private const int ROUNDS = 6;

    /** Ledger rows without a scope, or codes without a flow: what a half-done erasure would leave behind. */
    private function orphans(): int
    {
        return count($this->rows(
            'SELECT l.`id` FROM `' . Tables::LEDGER . '` l LEFT JOIN `' . Tables::SCOPES . '` s ON s.`id` = l.`scope_id` WHERE s.`id` IS NULL',
        )) + count($this->rows(
            'SELECT c.`id` FROM `' . Tables::CODES . '` c LEFT JOIN `' . Tables::LEDGER . '` l ON l.`id` = c.`flow_id` WHERE l.`id` IS NULL',
        ));
    }

    /** Materialize x Invalidate: never a verifiable code on an invalidated flow, whichever goes first. */
    public function testMaterializeAndInvalidateRacingNeverLeaveAVerifiableCode(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $id = 'mi' . $round;
            $flow = $this->started($id);
            $verdicts = $this->race([
                ['op' => 'materialize', 'actor' => $id, 'flow' => $flow->value],
                ['op' => 'invalidate', 'actor' => $id],
            ]);

            self::assertSame('invalidated', $verdicts[1]['result']);
            self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($flow), 'The invalidation always wins in the end (round ' . $round . ').');
            self::assertNull($this->flowRow($flow)['active_slot']);

            if ($verdicts[0]['result'] === 'materialized') {
                self::assertSame(
                    InvalidVerificationCodeException::class,
                    $this->thrown(fn() => $this->service->verify($this->actor($id), $this->email(), (string) $verdicts[0]['code'])),
                    'The code issued just before the invalidation is dead.',
                );
            } else {
                self::assertSame(FlowInvalidatedException::class, $verdicts[0]['class'] ?? null);
                self::assertSame(0, count($this->rows('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $flow->value)), 'No code was issued after the invalidation.');
            }
        }
    }

    /** Invalidate x Verify: the correct code is consumed XOR the flow invalidated, never both. */
    public function testInvalidateAndVerifyRacingNeverBothSucceed(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $id = 'iv' . $round;
            $issued = $this->issued($id);
            $verdicts = $this->race([
                ['op' => 'verify', 'actor' => $id, 'code' => $issued->reveal()],
                ['op' => 'invalidate', 'actor' => $id],
            ]);

            $verified = $verdicts[0]['result'] === 'verified';

            self::assertSame($verified ? 0 : 1, $verdicts[1]['count'], 'Invalidation counts a flow only if verification did not consume it first (round ' . $round . ').');
            self::assertSame($verified ? FlowStateEnum::Consumed : FlowStateEnum::Invalidated, $this->stateOf($issued->flowId));

            if (!$verified) {
                self::assertSame(InvalidVerificationCodeException::class, $verdicts[0]['class'] ?? null);
            }
        }
    }

    /** Invalidate x Start: at most one live flow, and the replaced flow is never left usable. */
    public function testInvalidateAndAReplacingStartRacingLeaveAtMostOneLiveFlow(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $id = 'is' . $round;
            $old = $this->issued($id);
            $verdicts = $this->race([
                ['op' => 'start', 'actor' => $id, 'clock' => '2026-06-01 10:02:00'],
                ['op' => 'invalidate', 'actor' => $id],
            ]);

            self::assertSame('started', $verdicts[0]['result'], 'The cooldown had passed (round ' . $round . ').');
            self::assertSame(FlowStateEnum::Invalidated, $this->stateOfEither($old->flowId->value), 'The old flow is gone either way.');
            self::assertLessThanOrEqual(1, count($this->rows('SELECT `id` FROM `' . Tables::LEDGER . "` WHERE `active_slot` IS NOT NULL AND `scope_id` = " . $this->intCol($this->scopeRow($id), 'id'))));
        }
    }

    private function stateOfEither(int $flowId): FlowStateEnum
    {
        $state = $this->stateOf($flowId);

        return $state === FlowStateEnum::Superseded ? FlowStateEnum::Invalidated : $state;
    }

    /** Erase x Start / Materialize / Verify: the erasure always completes and no half-erased row is left. */
    public function testEraseRacingStartMaterializeAndVerifyNeverLeavesAnOrphan(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $id = 'e' . $round;
            $issued = $this->issued($id);
            $open = $this->started($id . 'm');

            $verdicts = $this->race([
                ['op' => 'erase', 'actor' => $id],
                ['op' => 'start', 'actor' => $id, 'clock' => '2026-06-01 10:02:00'],
                ['op' => 'verify', 'actor' => $id, 'code' => $issued->reveal()],
                ['op' => 'erase', 'actor' => $id . 'm'],
                ['op' => 'materialize', 'actor' => $id . 'm', 'flow' => $open->value],
            ]);

            self::assertSame('erased', $verdicts[0]['result'], 'Erasure completes (round ' . $round . ').');
            self::assertSame('erased', $verdicts[3]['result']);
            self::assertSame(0, $this->orphans(), 'No ledger row without its scope, no code without its flow (round ' . $round . ').');
            self::assertContains($verdicts[1]['result'], ['started', 'cooldown']);
            self::assertContains($verdicts[2]['result'], ['verified', 'error']);
            self::assertContains($verdicts[4]['result'], ['materialized', 'error']);

            $this->service->eraseActor($this->actor($id));
            $this->service->eraseActor($this->actor($id . 'm'));

            self::assertSame(0, $this->orphans());
            self::assertSame(0, count($this->rows('SELECT `id` FROM `' . Tables::SCOPES . "` WHERE `actor_id` IN ('" . $id . "', '" . $id . "m')")), 'A rerun leaves nothing of the actor.');
        }
    }

    /** Erase x Purge: both delete by primary key under SKIP LOCKED; nothing is orphaned and the actor is gone. */
    public function testEraseAndPurgeRacingNeverLeaveAnOrphan(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $id = 'ep' . $round;
            $this->issued($id);
            $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `state` = 'expired', `active_slot` = NULL, `ended_at` = `created_at`");

            $verdicts = $this->race([
                ['op' => 'erase', 'actor' => $id],
                ['op' => 'purge', 'actor' => $id, 'clock' => '2026-06-05 10:00:00', 'retention' => 86400],
            ]);

            self::assertSame('purged', $verdicts[1]['result']);
            self::assertSame(0, $this->orphans(), 'Round ' . $round);

            $this->service->eraseActor($this->actor($id));
            self::assertSame(0, $this->countRows(Tables::LEDGER), 'Whatever the purge skipped, a rerun erases.');
        }
    }

    /** Purge x Start: a scope deleted by the purge while a start needs it is re-created; the start still succeeds. */
    public function testPurgeAndStartRacingOnAnIdleScopeAlwaysEndWithOneLiveFlowAndItsScope(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $id = 'ps' . $round;
            $flow = $this->started($id);
            $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $flow->value);

            $verdicts = $this->race([
                ['op' => 'purge', 'actor' => $id, 'clock' => '2026-06-06 10:00:00', 'retention' => 86400],
                ['op' => 'start', 'actor' => $id, 'clock' => '2026-06-06 10:00:00'],
            ]);

            self::assertSame('purged', $verdicts[0]['result']);
            self::assertSame('started', $verdicts[1]['result'], 'The start meets the purge in any order and still succeeds (round ' . $round . ').');
            self::assertSame(0, $this->orphans());
            self::assertSame(1, count($this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . (int) $verdicts[1]['flow'] . ' AND `active_slot` IS NOT NULL')));
        }
    }

    /** Purge x Verify: the purge never deletes a live flow, so a verification is never turned into a miss. */
    public function testPurgeAndVerifyRacingNeverLoseALiveCode(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $id = 'pv' . $round;
            $issued = $this->issued($id);
            $verdicts = $this->race([
                ['op' => 'purge', 'actor' => $id, 'clock' => '2026-06-01 10:05:00', 'retention' => 86400],
                ['op' => 'verify', 'actor' => $id, 'code' => $issued->reveal()],
            ]);

            self::assertSame('verified', $verdicts[1]['result'], 'Round ' . $round);
            self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
            self::assertSame(0, $verdicts[0]['flows']);
        }
    }
}
