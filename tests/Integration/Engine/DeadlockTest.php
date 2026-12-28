<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Adapter\Pdo\TableBackedIssuanceThrottle;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\StaticKeys;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * A deadlock the server really detects, reached through the public operations: another process holds one lock and asks
 * for the one the operation holds (`Support/deadlock-peer.php`). Which failures count as a deadlock is a unit test
 * (`TransientFailureTest`); this proves what a caller sees when one happens.
 */
final class DeadlockTest extends RaceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS `deadlock_weight` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS `consumer_work` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
        $this->pdo->exec('INSERT INTO `consumer_work` (`id`) VALUES (1)');
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->pdo->exec('DROP TABLE IF EXISTS `deadlock_weight`, `consumer_work`');
        }
    }

    /**
     * Runs `$operation` against a peer that holds `$hold` and then asks for `$want`; returns what the operation threw.
     *
     * @param string|null $probe How the peer sees that the operation holds `$want`; `null` when the test already does.
     */
    private function against(string $hold, string $want, ?string $probe, callable $operation): ?Throwable
    {
        $gate = $this->openGate();

        try {
            $peer = $this->spawn(['gate' => $gate, 'hold' => $hold, 'want' => $want, 'probe' => $probe], 'deadlock-peer.php');
            $this->release($gate, 1);
            $thrown = null;

            try {
                $operation();
            } catch (Throwable $exception) {
                $thrown = $exception;
            }

            self::assertSame(['result' => 'survived'], $this->finish($peer), 'The server must pick this side, not the peer, as the victim.');

            return $thrown;
        } finally {
            $this->closeGate($gate);
        }
    }

    private function assertRetryableDeadlock(?Throwable $thrown): void
    {
        self::assertInstanceOf(VerificationInfrastructureException::class, $thrown);
        self::assertTrue($thrown->isRetryable(), 'The server rolled the whole transaction back, so a rerun is meaningful.');
        $cause = $thrown->getPrevious();
        self::assertInstanceOf(PDOException::class, $cause);
        self::assertSame(1213, $cause->errorInfo[1] ?? null, 'The cause is the deadlock the server reported.');
    }

    private static function lockScope(int $scopeId): string
    {
        return 'SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `id` = ' . $scopeId . ' FOR UPDATE';
    }

    private static function lockFlow(int $flowId): string
    {
        return 'SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $flowId . ' FOR UPDATE';
    }

    public function testADeadlockInALibraryTransactionIsRetryableAndKeepsNothing(): void
    {
        $issued = $this->issued();
        $scope = $this->intCol($this->scopeRow(), 'id');
        $service = VerificationFactory::fromPdo(
            $this->pdo,
            new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
            StaticKeys::single(),
            $this->clock,
            maxDeadlockRetries: 0,
        );

        $thrown = $this->against(
            self::lockFlow($issued->flowId->value),
            self::lockScope($scope),
            self::lockScope($scope) . ' SKIP LOCKED',
            fn() => $service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal())),
        );

        $this->assertRetryableDeadlock($thrown);
        self::assertSame(0, $this->intCol($this->flowRow($issued->flowId), 'flow_attempts'), 'The attempt was not charged.');
        self::assertSame(0, $this->intCol($this->scopeRow(), 'failure_total'));
        self::assertSame($issued->flowId->value, $service->verify($this->actor(), $this->email(), $issued->reveal())->flowId->value, 'The same call can run again.');
    }

    public function testTheDefaultReplayHidesADeadlockFromTheCaller(): void
    {
        $issued = $this->issued();
        $scope = $this->intCol($this->scopeRow(), 'id');

        $thrown = $this->against(
            self::lockFlow($issued->flowId->value),
            self::lockScope($scope),
            self::lockScope($scope) . ' SKIP LOCKED',
            fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal()),
        );

        self::assertNull($thrown);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId), 'The replayed transaction consumed the code.');
    }

    public function testADeadlockInTheConsumersTransactionIsRetryableBecauseTheServerRolledEverythingBack(): void
    {
        $flow = $this->started();
        $scope = $this->intCol($this->scopeRow(), 'id');
        $this->clock->advance('+301 seconds');
        $this->pdo->beginTransaction();
        $this->pdo->exec('INSERT INTO `consumer_work` (`id`) VALUES (2)');
        $wanted = 'SELECT `id` FROM `consumer_work` WHERE `id` = 1 FOR UPDATE';
        self::assertCount(1, $this->rows($wanted), 'The consumer holds the row the peer will ask for.');

        $thrown = $this->against(
            self::lockScope($scope),
            $wanted,
            null,
            fn() => $this->service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer),
        );

        $this->assertRetryableDeadlock($thrown);
        self::assertCount(1, $this->rows('SELECT `id` FROM `consumer_work`'), 'The consumer\'s earlier insert is gone before the consumer rolled anything back.');

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow), 'The flow that would have been replaced is untouched.');
    }

    /**
     * The built-in throttle only reads, so it takes part in a deadlock only where a plain read locks what it reads: in a
     * `SERIALIZABLE` transaction of the consumer. The peer locks the scope by its key, as the engine does: the throttle
     * reads indexes alone, so a row locked by its id would not make it wait.
     */
    #[DataProvider('throttleEntryPoints')]
    public function testADeadlockThatHitsTheBuiltInThrottle(bool $calledDirectly): void
    {
        $this->started();
        $policies = new VerificationPolicyRegistry([Policies::email()]);
        $throttle = new TableBackedIssuanceThrottle($this->pdo, $this->clock, $policies, new FlowRepository($this->pdo));
        $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $this->pdo->beginTransaction();
        $wanted = 'SELECT `id` FROM `consumer_work` WHERE `id` = 1 FOR UPDATE';
        self::assertCount(1, $this->rows($wanted), 'The consumer holds the row the peer will ask for.');

        $scopeByKey = 'SELECT `id` FROM `' . Tables::SCOPES . "` WHERE `actor_type` = 'customer' AND `actor_id` = '42' AND `purpose` = 'email_verification' FOR UPDATE";

        $thrown = $this->against($scopeByKey, $wanted, null, function () use ($throttle, $calledDirectly): void {
            $actor = $this->actor();

            if ($calledDirectly) {
                $throttle->assertAllowed($actor->type, $actor->id, $this->email());
            } else {
                $throttle->assertAllowedAt($actor->type, $actor->id, $this->email(), $this->clock->now());
            }
        });

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        if ($calledDirectly) {
            $this->assertRetryableDeadlock($thrown);
        } else {
            self::assertInstanceOf(PDOException::class, $thrown, 'The engine gets the original, which is what its replay recognises.');
            self::assertSame(1213, $thrown->errorInfo[1] ?? null);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function throttleEntryPoints(): iterable
    {
        yield 'called by a consumer' => [true];
        yield 'called as the engine calls it' => [false];
    }
}
