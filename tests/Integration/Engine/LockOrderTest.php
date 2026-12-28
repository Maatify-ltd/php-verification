<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Closure;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\PurgeReportDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\InterleavingPdo;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\ValueObject\IssuedCode;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The order of a scope's two locks. A request (`startFlow`, `verify`) locks the scope's unique key first and its row
 * next. Whoever holds the row and then waits for the key makes a deadlock with it: a delete, which needs both, or a
 * consumer's transaction that locked the scope and then starts a flow.
 *
 * Every test reads the server's own deadlock counter: a library-owned transaction is replayed after a deadlock, so its
 * result alone would hide one. The request runs in its own process and is placed right before a chosen statement.
 */
final class LockOrderTest extends RaceTestCase
{
    private const string UNIQUE_KEY = '`actor_type` = \'customer\' AND `actor_id` = \'42\' AND `purpose` = \'email_verification\'';

    private InterleavingPdo $connection;

    private PDO $other;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = IntegrationDatabase::connect(InterleavingPdo::class);
        self::assertInstanceOf(InterleavingPdo::class, $connection);
        $this->connection = $connection;
        // The stricter setting: it also refuses a lock taken after a plain read of the same transaction.
        $this->connection->exec('SET SESSION innodb_snapshot_isolation = ON');
        $this->pdo = $this->connection;
        $this->service = $this->build();
        $this->other = IntegrationDatabase::connect();
    }

    public function testARequestForAScopeThePurgeIsDeletingNeverDeadlocksWithIt(): void
    {
        $this->started();
        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '`');

        $verdict = $this->withARequestBefore(['DELETE FROM `' . Tables::SCOPES . '`'], function (): void {
            self::assertSame(1, $this->purge()->scopesDeleted);
        });

        self::assertSame('started', $verdict['result']);
    }

    public function testARequestForAScopeTheErasureIsDeletingNeverDeadlocksWithIt(): void
    {
        $this->issued();

        $verdict = $this->withARequestBefore(['DELETE FROM `' . Tables::SCOPES . '`'], function (): void {
            self::assertSame(ErasureStatusEnum::Erased, $this->service->eraseActor($this->actor())->database);
        });

        self::assertSame('started', $verdict['result']);
    }

    /** The request holds the key and waits for the row: the erasure leaves the row, waits its turn and finishes the job. */
    public function testARequestAlreadyWaitingForTheScopeIsLetThroughAndErasedToo(): void
    {
        $this->issued();

        $verdict = $this->withARequestBefore([Tables::SCOPES, '`purpose` = ? FOR UPDATE SKIP LOCKED'], function (): void {
            self::assertSame(ErasureStatusEnum::Erased, $this->service->eraseActor($this->actor())->database);
        });

        self::assertSame('started', $verdict['result']);
        self::assertSame(0, $this->countRows(Tables::SCOPES));
        self::assertSame(0, $this->countRows(Tables::LEDGER));
    }

    /**
     * The erasure waits for the row holding nothing, so it is never in the way of what the consumer's transaction, which
     * holds the row, does next.
     */
    public function testAnErasureWaitingForAConsumersTransactionHoldsNothingItNeeds(): void
    {
        $verdict = $this->whileAnotherWaitsForAConsumersTransaction(
            ['op' => 'erase'],
            static fn(self $test): mixed => $test->service->invalidateAllFor($test->actor(), $test->email(), TransactionOwnershipEnum::Consumer),
        );

        self::assertSame('erased', $verdict['result']);
        self::assertSame(0, $this->countRows(Tables::SCOPES));
    }

    /** @return iterable<string, array{Closure(self, IssuedCode): mixed}> */
    public static function consumerOwnedLocks(): iterable
    {
        yield 'invalidateAllFor, one purpose' => [static fn(self $test, IssuedCode $code): mixed => $test->service->invalidateAllFor($test->actor(), $test->email(), TransactionOwnershipEnum::Consumer)];
        yield 'invalidateAllFor, every purpose' => [static fn(self $test, IssuedCode $code): mixed => $test->service->invalidateAllFor($test->actor(), ownership: TransactionOwnershipEnum::Consumer)];
        yield 'releaseIssuance' => [static fn(self $test, IssuedCode $code): mixed => $test->service->releaseIssuance($code, TransactionOwnershipEnum::Consumer)];
    }

    /**
     * The consumer's transaction goes on to need the key of the scope it already locked. A request must not be holding
     * that key while it waits for the row, and nothing replays the consumer's transaction when it is the one that fails.
     *
     * @param Closure(self, IssuedCode): mixed $lock
     */
    #[DataProvider('consumerOwnedLocks')]
    public function testAConsumersTransactionThatEndsAFlowAndStartsAnotherNeverDeadlocksWithARequest(Closure $lock): void
    {
        $verdict = $this->whileAnotherWaitsForAConsumersTransaction(['op' => 'start'], $lock);

        self::assertSame('cooldown', $verdict['result'], 'The request sees the flow the consumer committed.');
        self::assertSame(1, $this->liveFlows());
    }

    /**
     * What the consumer's transaction holds until it commits is its own scope, not those of the actors next to it.
     *
     * @param Closure(self, IssuedCode): mixed $lock
     */
    #[DataProvider('consumerOwnedLocks')]
    public function testAConsumersTransactionDoesNotHoldBackOtherActorsWhoHaveAScope(Closure $lock): void
    {
        $code = $this->issued();
        $this->other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $others = $this->build(pdo: $this->other);
        $neighbours = ['41', '411', '42-', '420'];

        foreach ($neighbours as $id) {
            $others->startFlow($this->actor($id), $this->email());
        }

        $this->clock->advance('+301 seconds');
        $this->pdo->beginTransaction();
        $lock($this, $code);

        foreach ($neighbours as $id) {
            self::assertInstanceOf(StartedDTO::class, $others->startFlow($this->actor($id), $this->email()), 'Actor ' . $id . ' did not wait.');
        }

        $this->pdo->commit();
    }

    /**
     * Locks the scope in a consumer's transaction, waits until `$job` in another process waits for it, then starts a flow
     * in that same transaction and commits.
     *
     * @param array<string, mixed> $job
     * @param Closure(self, IssuedCode): mixed $lock
     *
     * @return array<string, int|string> What the other process answered.
     */
    private function whileAnotherWaitsForAConsumersTransaction(array $job, Closure $lock): array
    {
        $code = $this->issued();
        $deadlocks = $this->counter('Innodb_deadlocks');
        $gate = $this->openGate();

        try {
            $other = $this->spawn(['actor' => '42', 'clock' => self::CLOCK, 'gate' => $gate] + $job);
            $this->pdo->beginTransaction();
            $lock($this, $code);
            $this->clock->advance('+1 day');
            $this->release($gate, 1);
            $this->waitUntilATransactionWaits();
            $started = $this->service->startFlow($this->actor(), $this->email(), ownership: TransactionOwnershipEnum::Consumer);
            $this->pdo->commit();
            $verdict = $this->finish($other);
        } finally {
            $this->closeGate($gate);
        }

        self::assertInstanceOf(StartedDTO::class, $started);
        self::assertSame($deadlocks, $this->counter('Innodb_deadlocks'), 'The server found no deadlock, so no replay hid one.');

        return $verdict;
    }

    private function purge(): PurgeReportDTO
    {
        return VerificationFactory::purgeFromPdo($this->connection, new VerificationPolicyRegistry([Policies::email(), Policies::reset()]), $this->clock)->run(86400);
    }

    /**
     * @param list<string> $statement
     * @param Closure(): void $operation
     *
     * @return array<string, int|string> What the request answered.
     */
    private function withARequestBefore(array $statement, Closure $operation): array
    {
        $deadlocks = $this->counter('Innodb_deadlocks');
        $gate = $this->openGate();

        try {
            $request = $this->spawn(['op' => 'start', 'actor' => '42', 'clock' => self::CLOCK, 'gate' => $gate]);
            $this->connection->before($statement, function () use ($gate): void {
                $this->release($gate, 1);
                $this->waitUntilTheUniqueKeyIsHeld();
            });
            $operation();
            $verdict = $this->finish($request);
        } finally {
            $this->closeGate($gate);
        }

        self::assertSame(1, $this->connection->reached);
        self::assertSame($deadlocks, $this->counter('Innodb_deadlocks'), 'The server found no deadlock, so no replay hid one.');

        return $verdict;
    }

    private function counter(string $name): int
    {
        return $this->intCol($this->rows('SHOW GLOBAL STATUS LIKE \'' . $name . '\'')[0], 'Value');
    }

    private function waitUntilATransactionWaits(): void
    {
        $deadline = microtime(true) + 30;

        while ($this->counter('Innodb_row_lock_current_waits') === 0) {
            self::assertLessThan($deadline, microtime(true), 'The other process never waited for the scope.');
            usleep(1_000);
        }
    }

    /** Whoever holds it, the request or the delete itself: read from the unique key alone, so it says nothing of the row. */
    private function waitUntilTheUniqueKeyIsHeld(): void
    {
        $deadline = microtime(true) + 30;

        do {
            self::assertLessThan($deadline, microtime(true), 'Nobody took the unique key of the scope.');
            $free = $this->other->query('SELECT `purpose` FROM `' . Tables::SCOPES . '` WHERE ' . self::UNIQUE_KEY . ' LOCK IN SHARE MODE SKIP LOCKED');
            self::assertNotFalse($free);
        } while ($free->fetchAll() !== []);
    }
}
