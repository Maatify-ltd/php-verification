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
use PDO;

/**
 * Deleting a scope against a request for the same scope. A request (`startFlow`, `verify`) locks the scope's unique key
 * first and its row next; a delete needs both too. Whoever holds the row and then waits for the key makes a deadlock.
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
     * A consumer's transaction that holds the row through `invalidateAllFor` and then starts a flow takes the key last.
     * The erasure waits for the row holding nothing, so it is never in the way of that key.
     */
    public function testAnErasureWaitingForAConsumersTransactionHoldsNothingItNeeds(): void
    {
        $this->issued();
        $this->clock->advance('+1 day');
        $deadlocks = $this->counter('Innodb_deadlocks');
        $gate = $this->openGate();

        try {
            $erasure = $this->spawn(['op' => 'erase', 'actor' => '42', 'clock' => self::CLOCK, 'gate' => $gate]);
            $this->pdo->beginTransaction();
            $this->service->invalidateAllFor($this->actor(), $this->email(), TransactionOwnershipEnum::Consumer);
            $this->release($gate, 1);
            $this->waitUntilATransactionWaits();
            $started = $this->service->startFlow($this->actor(), $this->email(), ownership: TransactionOwnershipEnum::Consumer);
            $this->pdo->commit();
            $verdict = $this->finish($erasure);
        } finally {
            $this->closeGate($gate);
        }

        self::assertInstanceOf(StartedDTO::class, $started);
        self::assertSame('erased', $verdict['result']);
        self::assertSame($deadlocks, $this->counter('Innodb_deadlocks'));
        self::assertSame(0, $this->countRows(Tables::SCOPES));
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
            self::assertLessThan($deadline, microtime(true), 'The erasure never waited for the scope.');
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
