<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Closure;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\PurgeReportDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\InterleavingPdo;
use Maatify\Verification\Tests\Support\Policies;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The purge and the erasure lock the rows they delete, and nothing of another actor. A statement that names many rows, or
 * finds them through an index, lets the server read others too: it then locks those, or waits for them.
 *
 * The rows to delete are most of the table here, which is when the server prefers to read all of it. Both connections give
 * up after a second, so a wait is a failure and not a slow success.
 */
final class BatchLockTest extends EngineTestCase
{
    private const int ENDED = 240;

    private InterleavingPdo $connection;

    private PDO $other;

    /** The service on the other connection. */
    private CoreVerificationService $others;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = IntegrationDatabase::connect(InterleavingPdo::class);
        self::assertInstanceOf(InterleavingPdo::class, $connection);
        $this->connection = $connection;
        // The stricter setting: it also refuses a lock on a row that changed after the transaction's first plain read.
        $this->connection->exec('SET SESSION innodb_snapshot_isolation = ON, SESSION innodb_lock_wait_timeout = 1');
        $this->pdo = $this->connection;
        $this->service = $this->build();
        $this->other = IntegrationDatabase::connect();
        $this->other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->others = $this->build(pdo: $this->other);
    }

    protected function tearDown(): void
    {
        if ($this->other->inTransaction()) {
            $this->other->rollBack();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{Closure(self): void}> */
    public static function batches(): iterable
    {
        yield 'the purge' => [static function (self $test): void {
            self::assertSame(self::ENDED, $test->purge()->flowsDeleted);
        }];
        yield 'the erasure' => [static function (self $test): void {
            self::assertSame(ErasureStatusEnum::Erased, $test->service->eraseActor($test->actor('ended'))->database);
        }];
    }

    /** @param Closure(self): void $batch */
    #[DataProvider('batches')]
    public function testABatchDoesNotWaitForAnotherActorsOpenTransaction(Closure $batch): void
    {
        $this->endedFlows();
        $this->other->beginTransaction();
        $started = $this->others->startFlow($this->actor('other'), $this->email(), ownership: TransactionOwnershipEnum::Consumer);
        self::assertInstanceOf(StartedDTO::class, $started);

        $batch($this);

        $this->other->commit();
        self::assertSame(FlowStateEnum::Open, $this->stateOf($started->flowId));
        self::assertSame([], $this->endedRows());
    }

    /**
     * The scope before this one replaced its flow, and its transaction is still open.
     *
     * @param Closure(self): void $batch
     */
    #[DataProvider('batches')]
    public function testABatchDoesNotWaitForAFlowReplacedNextToIt(Closure $batch): void
    {
        $this->started('before');
        $this->endedFlows();
        $this->clock->advance('+301 seconds');
        $this->replaceTheFlowBefore();

        $batch($this);

        self::assertSame([], $this->endedRows());
    }

    public function testThePurgeEndsAFlowNextToOneThatIsBeingReplaced(): void
    {
        $this->started('before');
        $due = $this->started('due');
        $this->clock->advance('+601 seconds');
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . '` SET `expires_at` = \'2026-07-01 10:00:00\' WHERE `id` < ' . $due->value);
        $this->replaceTheFlowBefore();

        self::assertSame(1, $this->purge()->flowsExpired);
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($due));
    }

    /** @param Closure(self): void $batch */
    #[DataProvider('batches')]
    public function testABatchHoldsBackNoOtherActorUntilItsCommit(Closure $batch): void
    {
        $this->endedFlows();
        $code = $this->issued('other');
        $answered = 0;
        $this->connection->beforeEachCommit(function () use ($code, &$answered): void {
            $this->others->issue($this->actor('new-' . $this->connection->reached), $this->email());

            if ($answered < 2) {
                self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->others->verify($this->actor('other'), $this->email(), $this->wrong($code->reveal()))));
                ++$answered;
            }
        });

        $batch($this);

        self::assertGreaterThan(1, $this->connection->reached, 'The rows took more than one batch.');
        self::assertSame(2, $answered);
        self::assertSame([], $this->endedRows());
    }

    /** @param Closure(self): void $batch */
    #[DataProvider('batches')]
    public function testACodeAnotherActorGetsDuringABatchDoesNotFailIt(Closure $batch): void
    {
        $this->endedFlows();
        $flow = $this->started('other');
        $this->connection->before([Tables::CODES, 'SKIP LOCKED'], fn() => $this->others->materialize($flow));

        $batch($this);

        self::assertSame(1, $this->connection->reached);
        self::assertSame(FlowStateEnum::Active, $this->stateOf($flow));
        self::assertSame([], $this->endedRows());
    }

    /**
     * Two scopes created one after the other are neighbours in the ledger's indexes. The first one's request comes right
     * before the statement that ends the second one's flow.
     */
    public function testThePurgeEndsAFlowWithoutHoldingBackTheScopeBeforeIt(): void
    {
        $this->started('before');
        $due = $this->started('due');
        $this->endedFlows();
        $this->clock->advance('+301 seconds');
        $this->started('before');
        $this->clock->advance('+400 seconds');
        $this->beforeTheFlowEnds();

        self::assertSame(2, $this->purge()->flowsExpired, 'This flow and the live one of the actor with the old flows.');
        self::assertSame(1, $this->connection->reached);
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($due));
    }

    public function testEndingALapsedReservationDoesNotHoldBackTheScopeBeforeIt(): void
    {
        $this->started('before');
        $due = $this->issued('due');
        $this->endedFlows();
        $this->service->verify($this->actor('due'), $this->email(), $due->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        $this->clock->advance('+301 seconds');
        $this->beforeTheFlowEnds();

        $this->started('due');

        self::assertSame(1, $this->connection->reached);
        self::assertSame(FlowStateEnum::ConsumeUnconfirmed, $this->stateOf($due->flowId));
    }

    private function replaceTheFlowBefore(): void
    {
        $this->other->beginTransaction();
        self::assertInstanceOf(StartedDTO::class, $this->others->startFlow($this->actor('before'), $this->email(), ownership: TransactionOwnershipEnum::Consumer));
    }

    private function beforeTheFlowEnds(): void
    {
        $this->connection->before(['UPDATE `' . Tables::LEDGER . '`', '`ended_at`'], function (): void {
            self::assertInstanceOf(StartedDTO::class, $this->others->startFlow($this->actor('before'), $this->email()));
        });
    }

    /** One actor's old ended flows, every second one with a stored code, and a live one. */
    private function endedFlows(): void
    {
        $this->started('ended');
        $scope = $this->intCol($this->scopeRow('ended'), 'id');
        $row = '(' . $scope . ', \'expired\', \'2026-05-01 10:00:00\', \'2026-05-01 10:10:00\', \'2026-05-01 10:10:00\', 3)';
        $this->pdo->exec('INSERT INTO `' . Tables::LEDGER . '` (`scope_id`, `state`, `created_at`, `expires_at`, `ended_at`, `max_attempts`) VALUES ' . implode(', ', array_fill(0, self::ENDED, $row)));
        $this->pdo->exec(
            'INSERT INTO `' . Tables::CODES . '` (`flow_id`, `fingerprint`, `kind`, `key_version`, `created_at`, `expires_at`) '
            . 'SELECT `id`, REPEAT(\'x\', 32), \'otp\', 1, `created_at`, `expires_at` FROM `' . Tables::LEDGER . '` WHERE `state` = \'expired\' AND `id` % 2 = 0',
        );
        $this->rows('ANALYZE TABLE `' . Tables::LEDGER . '`, `' . Tables::CODES . '`');
    }

    /** @return list<array<string, mixed>> */
    private function endedRows(): array
    {
        return $this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `created_at` < \'2026-05-02\' UNION SELECT `id` FROM `' . Tables::CODES . '` WHERE `created_at` < \'2026-05-02\'');
    }

    private function purge(): PurgeReportDTO
    {
        return VerificationFactory::purgeFromPdo($this->connection, new VerificationPolicyRegistry([Policies::email(), Policies::reset()]), $this->clock)->run(86400);
    }
}
