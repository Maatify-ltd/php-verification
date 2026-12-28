<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Support\ErasableThrottle;
use Maatify\Verification\Tests\Support\RecordingCache;
use Maatify\Verification\Adapter\NullThrottle;

/**
 * `eraseActor` (design 3.8, D16): every row that carries the actor is deleted, per scope under its lock, in
 * batches that skip rows locked elsewhere; the report speaks for the database, the cache and the throttle
 * separately.
 */
final class EraseTest extends EngineTestCase
{
    /** Issues codes in two purposes for the actor and one for another actor, with a few ended flows in between. */
    private function populate(): void
    {
        $first = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $first->reveal());
        $this->clock->advance('+2 minutes');
        $this->issued();
        $this->service->issue($this->actor(), $this->reset());
        $this->issued('7');
    }

    private function rowsOf(string $id): int
    {
        return count($this->rows(
            'SELECT l.`id` FROM `' . Tables::LEDGER . '` l JOIN `' . Tables::SCOPES . "` s ON s.`id` = l.`scope_id` WHERE s.`actor_id` = '" . $id . "'",
        ));
    }

    public function testItDeletesEveryRowOfTheActorAndOnlyOfTheActor(): void
    {
        $this->populate();

        $report = $this->service->eraseActor($this->actor());

        self::assertSame(ErasureStatusEnum::Erased, $report->database);
        self::assertSame(ErasureStatusEnum::NotApplicable, $report->cache);
        self::assertSame(ErasureStatusEnum::NotApplicable, $report->throttle);
        self::assertTrue($report->isComplete());
        self::assertSame(0, $this->rowsOf('42'));
        self::assertSame(0, count($this->rows('SELECT `id` FROM `' . Tables::SCOPES . "` WHERE `actor_id` = '42'")));
        self::assertSame(1, $this->rowsOf('7'), 'Another actor keeps its flow.');
        self::assertSame(1, $this->countRows(Tables::CODES), 'Only the other actor\'s code is left.');
        self::assertSame(1, $this->countRows(Tables::SCOPES));
    }

    public function testItIsIdempotentAndAnUnknownActorIsAlreadyClear(): void
    {
        $this->populate();
        $this->service->eraseActor($this->actor());

        self::assertTrue($this->service->eraseActor($this->actor())->isComplete());
        self::assertTrue($this->service->eraseActor($this->actor('nobody'))->isComplete());
        self::assertSame(1, $this->countRows(Tables::SCOPES));
    }

    public function testALaterUseOfTheSameIdStartsFresh(): void
    {
        $this->issued();
        $this->service->eraseActor($this->actor());

        self::assertInstanceOf(StartedDTO::class, $this->service->startFlow($this->actor(), $this->email()), 'No cooldown or budget survives the erasure.');
    }

    public function testItRefusesToRunInsideAnOpenTransaction(): void
    {
        $this->issued();
        $this->pdo->beginTransaction();

        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->eraseActor($this->actor())));
        $this->pdo->rollBack();

        self::assertSame(1, $this->rowsOf('42'), 'Nothing was deleted.');
    }

    public function testManyFlowsAreErasedInBatches(): void
    {
        $this->issued();
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `state` = 'consumed', `active_slot` = NULL, `ended_at` = `created_at` + INTERVAL 1 SECOND");
        $scopeId = $this->intCol($this->scopeRow(), 'id');

        for ($i = 0; $i < 230; ++$i) {
            $this->pdo->exec(
                'INSERT INTO `' . Tables::LEDGER . '` (`scope_id`, `state`, `created_at`, `expires_at`, `ended_at`, `max_attempts`) '
                . "VALUES ({$scopeId}, 'expired', '2026-05-01 10:00:00.000000', '2026-05-01 10:10:00.000000', '2026-05-01 10:10:00.000000', 5)",
            );
        }

        self::assertSame(231, $this->rowsOf('42'));
        self::assertTrue($this->service->eraseActor($this->actor())->isComplete());
        self::assertSame(0, $this->rowsOf('42'));
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    /**
     * A flow row a consumer holds locked is skipped, never waited for: the rest is erased, the report says
     * `Failed` for the database and the row stays until a rerun once the consumer is done.
     */
    public function testARowLockedByAConsumerIsSkippedReportedAndErasedOnARerun(): void
    {
        $locked = $this->issued();
        $this->clock->advance('+2 minutes');
        $newer = $this->issued();

        $consumer = $this->holdFlowLock($locked->flowId->value);

        $report = $this->service->eraseActor($this->actor());

        self::assertSame(ErasureStatusEnum::Failed, $report->database);
        self::assertFalse($report->isComplete());
        self::assertSame(1, $this->rowsOf('42'), 'Only the locked flow is left.');
        self::assertSame(FlowStateEnum::Superseded, $this->stateOf($locked->flowId));
        self::assertSame(0, count($this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $newer->flowId->value)));

        $consumer->rollBack();

        self::assertTrue($this->service->eraseActor($this->actor())->isComplete());
        self::assertSame(0, $this->rowsOf('42'));
        self::assertSame(0, count($this->rows('SELECT `id` FROM `' . Tables::SCOPES . "` WHERE `actor_id` = '42'")));
    }

    /**
     * F8-R1-02: a consumer holds a code row while its flow row is free. The erasure does not wait, defers that
     * whole flow (no half-erased pair), reports `Failed` rather than a false `Erased`, and a rerun finishes.
     */
    public function testAFlowWhoseCodeRowIsLockedIsDeferredWholeReportedAndErasedOnARerun(): void
    {
        $locked = $this->issued();
        $this->clock->advance('+2 minutes');
        $newer = $this->issued();
        $holder = $this->holdCodeLock($locked->flowId->value);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');

        $started = microtime(true);
        $report = $this->service->eraseActor($this->actor());

        self::assertLessThan(2.0, microtime(true) - $started, 'No wait on a locked code row.');
        self::assertSame(ErasureStatusEnum::Failed, $report->database);
        self::assertFalse($report->isComplete());
        self::assertSame(1, $this->rowsOf('42'), 'Only the deferred flow is left.');
        self::assertCount(1, $this->rows('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $locked->flowId->value), 'Its code stays with it.');
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $newer->flowId->value));

        $holder->rollBack();

        self::assertTrue($this->service->eraseActor($this->actor())->isComplete());
        self::assertSame(0, $this->rowsOf('42'));
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    /**
     * F8-R3-01: the codes of the first batch's worth of flows are locked while their ledger rows are free, so a
     * traversal that re-reads the lowest ids each batch picks the same deferred rows forever. The erasure must
     * move past them, delete the later pairs, report `Failed` and leave the locked pairs intact; a rerun after
     * the locks clear finishes.
     */
    public function testALockedPrefixOfFlowsDoesNotHideLaterEligibleFlows(): void
    {
        $this->issued();
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `state` = 'consumed', `active_slot` = NULL, `ended_at` = `created_at` + INTERVAL 1 SECOND");
        $scopeId = $this->intCol($this->scopeRow(), 'id');
        $this->pdo->exec('DELETE FROM `' . Tables::CODES . '`');

        $flowIds = [];

        for ($i = 0; $i < 105; ++$i) {
            $this->pdo->exec(
                'INSERT INTO `' . Tables::LEDGER . '` (`scope_id`, `state`, `created_at`, `expires_at`, `ended_at`, `max_attempts`) '
                . "VALUES ({$scopeId}, 'expired', '2026-05-01 10:00:00.000000', '2026-05-01 10:10:00.000000', '2026-05-01 10:10:00.000000', 5)",
            );
            $flowId = (int) $this->pdo->lastInsertId();
            $flowIds[] = $flowId;
            $this->pdo->exec(
                'INSERT INTO `' . Tables::CODES . '` (`flow_id`, `fingerprint`, `kind`, `key_version`, `created_at`, `expires_at`) '
                . "VALUES ({$flowId}, UNHEX(REPEAT('ab', 32)), 'otp', 1, '2026-05-01 10:00:00.000000', '2026-05-01 10:10:00.000000')",
            );
        }

        $lockedIds = array_slice($flowIds, 0, 100);
        $holder = $this->holdCodeLocks($lockedIds);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');

        // Counted, not timed: the erasure sends a few statements per row, so its time depends on the machine.
        $waits = $this->counter('Innodb_row_lock_waits');
        $report = $this->service->eraseActor($this->actor());

        self::assertSame($waits, $this->counter('Innodb_row_lock_waits'), 'No wait on a locked code row.');
        self::assertSame(ErasureStatusEnum::Failed, $report->database, 'Deferred rows remain, so the erasure is not claimed.');
        self::assertSame(
            $lockedIds,
            array_map(
                fn(array $row): int => $this->intCol($row, 'id'),
                $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` IN (' . implode(', ', $flowIds) . ') ORDER BY `id`'),
            ),
            'Every later eligible flow is erased and every locked pair is intact.',
        );
        self::assertSame(100, $this->countRows(Tables::CODES), 'Only the locked codes remain.');

        $holder->rollBack();

        self::assertTrue($this->service->eraseActor($this->actor())->isComplete());
        self::assertSame(0, $this->rowsOf('42'));
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testTheCacheIsDroppedAndAFailureIsReportedWithoutClaimingCompleteErasure(): void
    {
        $cache = new RecordingCache();
        $service = $this->build(cache: $cache);
        $service->issue($this->actor(), $this->email());
        $cache->dropped = []; // the setup's own writes dropped the actor too (P6); only what follows is under test

        $report = $service->eraseActor($this->actor());

        self::assertSame(ErasureStatusEnum::Erased, $report->cache);
        self::assertSame([$this->actor()->canonical()], $cache->dropped);
        self::assertTrue($report->isComplete());

        $broken = $this->build(cache: new RecordingCache(failing: true))->eraseActor($this->actor());

        self::assertSame(ErasureStatusEnum::Failed, $broken->cache);
        self::assertSame(ErasureStatusEnum::Erased, $broken->database);
        self::assertFalse($broken->isComplete());
    }

    public function testAnErasableThrottleIsAskedOnceAndAFailureIsReported(): void
    {
        $throttle = new ErasableThrottle();
        $report = $this->build(throttle: $throttle)->eraseActor($this->actor());

        self::assertSame(ErasureStatusEnum::Erased, $report->throttle);
        self::assertSame(['customer:42'], $throttle->erased);

        $failing = $this->build(throttle: new ErasableThrottle(failing: true))->eraseActor($this->actor());

        self::assertSame(ErasureStatusEnum::Failed, $failing->throttle);
        self::assertFalse($failing->isComplete());
    }

    public function testAReplacementThrottleThatCannotEraseIsReportedAsNotErasable(): void
    {
        $plain = new class implements \Maatify\Verification\Contract\IssuanceThrottleInterface {
            public function assertAllowed(\Maatify\Verification\ValueObject\ActorType $actorType, string $actorId, \Maatify\Verification\ValueObject\VerificationPurpose $purpose): void {}
        };

        $report = $this->build(throttle: $plain)->eraseActor($this->actor());

        self::assertSame(ErasureStatusEnum::NotErasable, $report->throttle);
        self::assertFalse($report->isComplete(), 'Complete erasure is never claimed while actor data may remain outside the tables.');
        self::assertSame(ErasureStatusEnum::NotApplicable, $this->build(throttle: new NullThrottle())->eraseActor($this->actor())->throttle);
    }
}
