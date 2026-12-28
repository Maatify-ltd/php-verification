<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Closure;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\PurgeReportDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\InterleavingPdo;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\ValueObject\ConsumeReservation;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * The snapshot conflict (driver code 1020): with `innodb_snapshot_isolation` on, the server refuses to lock a row that
 * another session changed after the transaction's snapshot was opened, and rolls the whole transaction back. The
 * setting is off by default on MariaDB 11.4 and on by default since 11.6.2; the tests turn it on for the connection the
 * service uses.
 *
 * Each conflict is placed, not raced: the other session commits right before a chosen statement
 * ({@see InterleavingPdo}), or from inside one (`Support/statement-peer.php`).
 */
final class SnapshotConflictTest extends RaceTestCase
{
    private const int DAY = 86400;

    private const string BASE_SUFFIX = '_base';

    private InterleavingPdo $connection;

    private PDO $other;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = IntegrationDatabase::connect(InterleavingPdo::class);
        self::assertInstanceOf(InterleavingPdo::class, $connection);
        $this->connection = $connection;
        $this->connection->exec('SET SESSION innodb_snapshot_isolation = ON, SESSION innodb_lock_wait_timeout = 5');
        $this->pdo = $this->connection;
        $this->service = $this->build();
        $this->other = IntegrationDatabase::connect();
        $this->other->exec('CREATE TABLE IF NOT EXISTS `consumer_work` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
    }

    protected function tearDown(): void
    {
        if ($this->other->inTransaction()) {
            $this->other->rollBack();
        }

        try {
            parent::tearDown();
        } finally {
            foreach ([Tables::SCOPES, Tables::LEDGER] as $table) {
                $this->other->exec('DROP VIEW IF EXISTS `' . $table . '`');
                $this->other->exec('DROP TABLE IF EXISTS `' . $table . self::BASE_SUFFIX . '`');
            }

            $this->other->exec('DROP FUNCTION IF EXISTS `pause_here`');
            $this->other->exec('DROP TABLE IF EXISTS `consumer_work`');
        }
    }

    private function purge(): PurgeReportDTO
    {
        return VerificationFactory::purgeFromPdo(
            $this->connection,
            new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
            $this->clock,
        )->run(self::DAY);
    }

    /**
     * Commits `$change` on another session while the statement that contains `$fragments` is running, right after it
     * read its first row of `$table`, and returns what `$operation` returned.
     *
     * The table is replaced by a view of itself whose filter calls a function; the function lets the other session
     * commit and only then returns.
     *
     * @param list<string> $fragments
     *
     * @template TResult
     *
     * @param callable(): TResult $operation
     *
     * @return TResult
     */
    private function whileReading(string $table, array $fragments, string $change, callable $operation): mixed
    {
        $names = ['reached' => 'reached-' . bin2hex(random_bytes(8)), 'go' => 'go-' . bin2hex(random_bytes(8))];
        $this->other->exec(
            'CREATE FUNCTION `pause_here`(`any_column` BIGINT UNSIGNED) RETURNS INT NOT DETERMINISTIC NO SQL BEGIN '
            . 'IF @pause = 1 THEN SET @pause = 0; DO RELEASE_LOCK(\'' . $names['reached'] . '\'); '
            . 'SET @resumed = GET_LOCK(\'' . $names['go'] . '\', 30); END IF; RETURN 1; END',
        );
        $this->other->exec('RENAME TABLE `' . $table . '` TO `' . $table . self::BASE_SUFFIX . '`');
        $this->other->exec('CREATE VIEW `' . $table . '` AS SELECT * FROM `' . $table . self::BASE_SUFFIX . '` WHERE `pause_here`(`id`) = 1');
        $this->connection->exec('DO GET_LOCK(\'' . $names['reached'] . '\', 0)');
        $gate = $this->openGate();

        try {
            $peer = $this->spawn(['gate' => $gate, 'sql' => $change] + $names, 'statement-peer.php');
            $this->release($gate, 1);
            $this->connection->before($fragments, fn() => $this->connection->exec('SET @pause = 1'));

            try {
                $result = $operation();
            } finally {
                $resumed = $this->connection->query('SELECT @resumed');
                $this->connection->exec('DO RELEASE_ALL_LOCKS()');
                $verdict = $this->finish($peer);
            }

            self::assertSame(['result' => 'changed', 'rows' => 1], $verdict);
            self::assertNotFalse($resumed);
            self::assertSame('1', (string) $resumed->fetchColumn(), 'The statement must resume only after the other session committed.');

            return $result;
        } finally {
            $this->closeGate($gate);
        }
    }

    private function scopeIdOf(string $actor): int
    {
        return $this->intCol($this->rows('SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `actor_id` = \'' . $actor . '\'')[0], 'id');
    }

    /** A flow whose reservation is over, held by a consumer that finalized it in time and has not committed yet. */
    private function finalizedNotCommitted(): ConsumeReservation
    {
        $code = $this->issued();
        $reservation = $this->service->verify($this->actor(), $this->email(), $code->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertNotNull($reservation);
        $this->other->beginTransaction();
        $this->build(pdo: $this->other)->finalizeConsumption($reservation);

        return $reservation;
    }

    private function thrownBy(callable $operation): ?Throwable
    {
        try {
            $operation();
        } catch (Throwable $thrown) {
            return $thrown;
        }

        return null;
    }

    private static function assertRetryableConflict(?Throwable $thrown): void
    {
        self::assertInstanceOf(VerificationInfrastructureException::class, $thrown);
        self::assertTrue($thrown->isRetryable(), 'The server rolled the whole transaction back, so a rerun is meaningful.');
        $cause = $thrown->getPrevious();
        self::assertInstanceOf(PDOException::class, $cause);
        self::assertSame(1020, $cause->errorInfo[1] ?? null, 'The cause is the conflict the server reported.');
    }

    public function testACodeRequestDuringTheScanOfIdleScopesDoesNotFailThePurge(): void
    {
        $this->started('kept');
        $this->started('idle');
        $kept = $this->scopeIdOf('kept');
        $idle = $this->scopeIdOf('idle');
        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '` WHERE `scope_id` = ' . $idle);

        $report = $this->whileReading(
            Tables::LEDGER,
            [Tables::SCOPES, 'NOT EXISTS'],
            'UPDATE `' . Tables::SCOPES . '` SET `failure_total` = 1, `failure_window_started_at` = \'2026-06-01 10:00:00\' WHERE `id` = ' . $idle,
            $this->purge(...),
        );

        self::assertSame(0, $report->scopesDeleted, 'A scope that began to count a failure meanwhile is kept.');
        self::assertCount(2, $this->rows('SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `id` IN (' . $kept . ', ' . $idle . ')'));
    }

    public function testAFlowThatEndsDuringTheScanOfEndedFlowsDoesNotFailThePurge(): void
    {
        $first = $this->started('first');
        $second = $this->started('second');
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . '` SET `state` = \'consumed\', `active_slot` = NULL, `ended_at` = `created_at`, `budget_mark` = 0 WHERE `id` = ' . $first->value);
        $this->clock->advance('+2 days');
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . '` SET `expires_at` = \'2026-07-01 10:00:00\' WHERE `id` = ' . $second->value);

        $report = $this->whileReading(
            Tables::SCOPES,
            [Tables::LEDGER, 'failure_base'],
            'UPDATE `' . Tables::LEDGER . '` SET `state` = \'invalidated\', `active_slot` = NULL, `ended_at` = `created_at` WHERE `id` = ' . $second->value,
            $this->purge(...),
        );

        self::assertGreaterThanOrEqual(1, $report->flowsDeleted);
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $first->value));
    }

    public function testAScopeThatGotANewFlowBeforeItWasLockedIsNotDeleted(): void
    {
        $this->started();
        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '`');
        $requesting = $this->build(pdo: $this->other);
        $this->connection->before([Tables::SCOPES, 'SKIP LOCKED'], fn() => $requesting->startFlow($this->actor(), $this->email()));

        self::assertSame(0, $this->purge()->scopesDeleted);
        self::assertSame(1, $this->connection->reached);
        self::assertCount(1, $this->rows('SELECT s.`id` FROM `' . Tables::SCOPES . '` s JOIN `' . Tables::LEDGER . '` l ON l.`scope_id` = s.`id` WHERE l.`state` = \'open\''));
    }

    /**
     * A request locks a scope through its unique key first and its primary key next. The purge must take them in the
     * same order: with the primary key first, its delete then waits for the key the request holds, and one of them fails.
     */
    public function testARequestForAScopeThePurgeIsDeletingNeverDeadlocksWithIt(): void
    {
        $this->started();
        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '`');
        $deadlocks = $this->deadlocks();
        $gate = $this->openGate();

        try {
            $request = $this->spawn(['op' => 'start', 'actor' => '42', 'clock' => self::CLOCK, 'gate' => $gate]);
            $this->connection->before(['DELETE FROM `' . Tables::SCOPES . '`'], function () use ($gate): void {
                $this->release($gate, 1);
                $this->waitUntilTheUniqueKeyIsHeld();
            });
            $report = $this->purge();
            $verdict = $this->finish($request);
        } finally {
            $this->closeGate($gate);
        }

        self::assertSame(1, $this->connection->reached);
        self::assertSame($deadlocks, $this->deadlocks(), 'The server found no deadlock, so no replay hid one.');
        self::assertSame(1, $report->scopesDeleted);
        self::assertSame('started', $verdict['result']);
    }

    private function deadlocks(): int
    {
        return $this->intCol($this->rows('SHOW GLOBAL STATUS LIKE \'Innodb_deadlocks\'')[0], 'Value');
    }

    /** Whoever holds it, the request or the purge itself: read from the unique key alone, so it says nothing of the row. */
    private function waitUntilTheUniqueKeyIsHeld(): void
    {
        $deadline = microtime(true) + 30;

        do {
            self::assertLessThan($deadline, microtime(true), 'Nobody took the unique key of the scope.');
            $free = $this->other->query('SELECT `purpose` FROM `' . Tables::SCOPES . '` WHERE `actor_type` = \'customer\' AND `actor_id` = \'42\' AND `purpose` = \'email_verification\' LOCK IN SHARE MODE SKIP LOCKED');
            self::assertNotFalse($free);
        } while ($free->fetchAll() !== []);
    }

    public function testFlowsAnotherRunDeletedBeforeTheyWereLockedAreNotCountedTwice(): void
    {
        $flow = $this->issued()->flowId;
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . '` SET `state` = \'expired\', `active_slot` = NULL, `ended_at` = `created_at`');
        $this->clock->advance('+2 days');
        $this->connection->before([Tables::LEDGER, 'IN (', 'SKIP LOCKED'], function (): void {
            $this->other->exec('DELETE FROM `' . Tables::CODES . '`');
            $this->other->exec('DELETE FROM `' . Tables::LEDGER . '`');
        });

        $report = $this->purge();

        self::assertSame(1, $this->connection->reached);
        self::assertSame([0, 0, 1], [$report->flowsDeleted, $report->codesDeleted, $report->scopesDeleted]);
        self::assertSame([], $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $flow->value));
    }

    public function testReleasingAnIssuanceBehindAnotherWriteOfTheScopeStillReleasesIt(): void
    {
        $code = $this->issued();
        $guessing = $this->build(pdo: $this->other);
        $this->connection->before([Tables::SCOPES, 'FOR UPDATE'], fn() => $this->thrown(fn() => $guessing->verify($this->actor(), $this->email(), $this->wrong($code->reveal()))));

        self::assertTrue($this->service->releaseIssuance($code));
        self::assertSame(1, $this->connection->reached);
        self::assertSame(1, $this->intCol($this->scopeRow(), 'failure_total'), 'The other session really wrote in between.');
        self::assertSame(FlowStateEnum::Released, $this->stateOf($code->flowId));
    }

    public function testAStartMeetingACommittedConsumptionStartsANewFlow(): void
    {
        $reservation = $this->finalizedNotCommitted();
        $this->clock->advance('+301 seconds');
        $this->connection->before(['SKIP LOCKED'], fn() => $this->other->commit());

        self::assertInstanceOf(StartedDTO::class, $this->service->startFlow($this->actor(), $this->email()));
        self::assertSame(1, $this->connection->reached);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId), 'The committed consumption stands.');
    }

    public function testAVerifyMeetingACommittedConsumptionChargesOneFailureOnly(): void
    {
        $reservation = $this->finalizedNotCommitted();
        $this->clock->advance('+301 seconds');
        $this->connection->before(['SKIP LOCKED'], fn() => $this->other->commit());

        self::assertInstanceOf(InvalidVerificationCodeException::class, $this->thrownBy(fn() => $this->service->verify($this->actor(), $this->email(), '000000')));
        self::assertSame(1, $this->connection->reached);
        self::assertSame(1, $this->intCol($this->scopeRow(), 'failure_total'), 'The transaction that was rolled back left no charge behind.');
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
    }

    public function testAnInvalidationMeetingACommittedConsumptionLeavesItConsumed(): void
    {
        $reservation = $this->finalizedNotCommitted();
        $this->connection->before(['UPDATE `' . Tables::LEDGER . '`'], fn() => $this->other->commit());

        self::assertSame(0, $this->service->invalidateAllFor($this->actor())->flowsInvalidated);
        self::assertSame(1, $this->connection->reached);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
    }

    public function testAConflictOnEveryAttemptEndsAsARetryableErrorAndKeepsNothing(): void
    {
        $code = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $code->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        $this->connection->before(
            ['UPDATE `' . Tables::LEDGER . '`'],
            fn() => $this->other->exec('UPDATE `' . Tables::LEDGER . '` SET `consume_until` = `consume_until` + INTERVAL 1 MICROSECOND WHERE `id` = ' . $code->flowId->value),
            everyTime: true,
        );

        self::assertRetryableConflict($this->thrownBy(fn() => $this->service->invalidateAllFor($this->actor())));
        self::assertSame(3, $this->connection->reached, 'The library reruns its own transaction a bounded number of times.');
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($code->flowId));
    }

    /** @return iterable<string, array{Closure(self, ConsumeReservation): mixed}> */
    public static function consumerOwnedOperations(): iterable
    {
        yield 'invalidateAllFor' => [static fn(self $test, ConsumeReservation $reservation): mixed => $test->service->invalidateAllFor($test->actor(), ownership: TransactionOwnershipEnum::Consumer)];
        yield 'finalizeConsumption' => [static fn(self $test, ConsumeReservation $reservation): mixed => $test->service->finalizeConsumption($reservation)];
    }

    /** @param Closure(self, ConsumeReservation): mixed $operation */
    #[DataProvider('consumerOwnedOperations')]
    public function testAConflictInTheConsumersTransactionIsRetryableBecauseTheServerRolledEverythingBack(Closure $operation): void
    {
        $code = $this->issued();
        $this->pdo->beginTransaction();
        $this->pdo->exec('INSERT INTO `consumer_work` (`id`) VALUES (1)');
        $read = $this->pdo->query('SELECT COUNT(*) FROM `consumer_work`');
        self::assertNotFalse($read);
        $read->fetchAll();
        $reservation = $this->build(pdo: $this->other)->verify($this->actor(), $this->email(), $code->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertNotNull($reservation);
        $thrown = $this->thrownBy(fn() => $operation($this, $reservation));
        $this->pdo->rollBack();

        self::assertRetryableConflict($thrown);
        self::assertSame(0, $this->countRows('consumer_work'), 'The consumer\'s own work is gone too: it starts a new transaction.');
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($code->flowId));
    }
}
