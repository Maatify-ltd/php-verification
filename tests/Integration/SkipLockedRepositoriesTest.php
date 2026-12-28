<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Repository\Pdo\CodeRepository;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use Maatify\Verification\Repository\Pdo\ScopeRepository;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\SchemaFixture;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Tests\Support\TransactionLeak;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Every `FOR UPDATE SKIP LOCKED` statement of the repositories, one by one: while another connection holds the row,
 * the statement leaves it out and returns at once; it never waits. A statement that lost its `SKIP LOCKED` would
 * wait for the holder instead, and with a one-second lock wait timeout that surfaces here as a timeout error. After
 * the holder lets go, the same call finds the row (so the first answer was the skipping, not an empty table).
 */
final class SkipLockedRepositoriesTest extends TestCase
{
    private PDO $pdo;
    private PDO $holder;
    private ScopeRepository $scopes;
    private FlowRepository $flows;
    private CodeRepository $codes;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        SchemaFixture::install($this->pdo);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->holder = IntegrationDatabase::connect();
        $this->scopes = new ScopeRepository($this->pdo);
        $this->flows = new FlowRepository($this->pdo);
        $this->codes = new CodeRepository($this->pdo);
        $this->now = new DateTimeImmutable('2026-05-06 07:08:09', new DateTimeZone('UTC'));
    }

    protected function tearDown(): void
    {
        if ($this->holder->inTransaction()) {
            $this->holder->rollBack();
        }

        $leaked = TransactionLeak::rollBackAndReport($this->pdo);
        SchemaFixture::drop($this->pdo);
        self::assertFalse($leaked, 'The test left a transaction open on its connection.');
    }

    private function scope(): int
    {
        return $this->scopes->lock(new ActorKey(new ActorType('customer'), '42'), new VerificationPurpose('email_verification'), $this->now)->id;
    }

    /** Holds the row on another connection until `release()`. */
    private function hold(string $table, string $where, int|string $value): void
    {
        $this->holder->beginTransaction();
        $statement = $this->holder->prepare('SELECT 1 FROM `' . $table . '` WHERE ' . $where . ' FOR UPDATE');
        $statement->execute([$value]);
        self::assertSame(1, $statement->rowCount(), 'The holder must really hold a row.');
    }

    private function release(): void
    {
        $this->holder->rollBack();
    }

    /** An ended flow old enough to be purged or erased. */
    private function endedFlow(int $scope): int
    {
        $flow = $this->flows->insertOpen($scope, $this->now->modify('-10 days'), $this->now->modify('-9 days'), 5);
        self::assertTrue($this->flows->end($flow, [FlowStateEnum::Open], FlowStateEnum::Expired, $this->now->modify('-9 days')));

        return $flow;
    }

    public function testTheScopeRowOfAHeldScopeIsSkipped(): void
    {
        $scope = $this->scope();
        $this->hold(Tables::SCOPES, '`id` = ?', $scope);

        self::assertNull($this->scopes->lockByIdSkipLocked($scope));

        $this->release();
        self::assertSame($scope, $this->scopes->lockByIdSkipLocked($scope)?->id);
    }

    public function testAHeldPurgeableScopeIsSkippedByThePurgeScan(): void
    {
        $scope = $this->scope();
        $this->hold(Tables::SCOPES, '`id` = ?', $scope);

        $candidates = $this->scopes->purgeCandidates($this->now->modify('+1 day'), 0, 10);
        self::assertSame([$scope], array_keys($candidates), 'A plain read sees it.');
        self::assertSame([], $this->scopes->lockPurgeable($candidates, $this->now->modify('+1 day')));

        $this->release();
        self::assertSame([$scope], $this->scopes->lockPurgeable($candidates, $this->now->modify('+1 day')));
    }

    public function testALapsedReservationAConsumerHoldsIsNotEnded(): void
    {
        $scope = $this->scope();
        $flow = $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5);
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `state` = 'active', `code_id` = 1 WHERE `id` = " . $flow);
        self::assertTrue($this->flows->reserve($flow, 'token', $this->now, 0));
        $this->hold(Tables::LEDGER, '`id` = ?', $flow);

        self::assertSame(0, $this->flows->endDueReservations($scope, $this->now));

        $this->release();
        self::assertSame(1, $this->flows->endDueReservations($scope, $this->now));
    }

    public function testASingleHeldFlowRowIsSkipped(): void
    {
        $scope = $this->scope();
        $flow = $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5);
        $this->hold(Tables::LEDGER, '`id` = ?', $flow);

        self::assertNull($this->flows->findForUpdateSkipLocked($flow));

        $this->release();
        self::assertSame($flow, $this->flows->findForUpdateSkipLocked($flow)?->id);
    }

    public function testAHeldEndedFlowIsSkippedByThePurgeScan(): void
    {
        $flow = $this->endedFlow($this->scope());
        $this->hold(Tables::LEDGER, '`id` = ?', $flow);

        self::assertSame([$flow], $this->flows->purgeCandidates($this->now->modify('-1 day'), 0, 10), 'A plain read sees it.');
        self::assertSame([], $this->flows->lockFlows([$flow], endedOnly: true));

        $this->release();
        self::assertSame([$flow], $this->flows->lockFlows([$flow], endedOnly: true));
    }

    public function testAHeldFlowIsLeftAloneByTheErasure(): void
    {
        $scope = $this->scope();
        $flow = $this->endedFlow($scope);
        $this->hold(Tables::LEDGER, '`id` = ?', $flow);

        self::assertSame([$flow], $this->flows->idsOf($scope, 0, 10), 'A plain read sees it.');
        self::assertSame([], $this->flows->lockFlows([$flow], endedOnly: false), 'It is not erased, and not waited for.');

        $this->release();
        self::assertSame([$flow], $this->flows->lockFlows([$flow], endedOnly: false));
    }

    public function testThePurgeNeverLocksALiveFlowAndTheErasureDoes(): void
    {
        $flow = $this->flows->insertOpen($this->scope(), $this->now, $this->now->modify('+10 minutes'), 5);

        self::assertSame([], $this->flows->lockFlows([$flow], endedOnly: true));
        self::assertSame([$flow], $this->flows->lockFlows([$flow], endedOnly: false));
    }

    public function testAFlowWhoseCodeRowIsHeldIsDeferredWholeByDeleteWithCodes(): void
    {
        $flow = $this->endedFlow($this->scope());
        $this->codes->insert($flow, random_bytes(32), CodeKindEnum::Token, 1, $this->now, $this->now->modify('+10 minutes'));
        $this->hold(Tables::CODES, '`flow_id` = ?', $flow);

        $this->pdo->beginTransaction();
        self::assertSame([0, 0], $this->flows->deleteWithCodes([$flow]), 'Neither the code nor the ledger entry is deleted.');
        $this->pdo->rollBack();
        self::assertNotNull($this->flows->find($flow));

        $this->release();
        $this->pdo->beginTransaction();
        self::assertSame([1, 1], $this->flows->deleteWithCodes([$flow]));
        $this->pdo->rollBack();
    }
}
