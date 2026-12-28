<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Adapter\Pdo\TableBackedIssuanceThrottle;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Service\PurgeExpiredCodes;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationInternalException;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use PDOException;
use Throwable;
use TypeError;

/**
 * D2 (PACKAGE_BUILDING_STANDARD section 7): the library converts a failure into a retryable infrastructure error only
 * for an operational condition it can classify (a deadlock or a lock wait timeout, where the server rolled the
 * work back). A programming error and an unclassified external failure surface unchanged, with the original cause.
 */
final class ErrorSemanticsTest extends EngineTestCase
{
    /** Runs `$operation` with the ledger table renamed away, then restores it. */
    private function withoutLedger(callable $operation): ?Throwable
    {
        $this->pdo->exec('RENAME TABLE `' . Tables::LEDGER . '` TO `ledger_away`');

        try {
            $operation();

            return null;
        } catch (Throwable $exception) {
            return $exception;
        } finally {
            $this->pdo->exec('RENAME TABLE `ledger_away` TO `' . Tables::LEDGER . '`');
        }
    }

    public function testAProgrammingErrorInsideAnOperationIsNotReportedAsAnInfrastructureFailure(): void
    {
        $keys = new class implements HashKeyProviderInterface {
            public function currentKeyVersion(): int
            {
                return 1;
            }

            public function masterKey(int $keyVersion): string
            {
                throw new TypeError('a bug in the host key provider');
            }
        };

        $thrown = null;

        try {
            $this->build(keys: $keys)->issue($this->actor(), $this->email());
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(TypeError::class, $thrown, 'A TypeError is a defect, never a retryable outage.');
    }

    public function testAnUnclassifiedStorageErrorInsideATransactionPropagatesUnchanged(): void
    {
        $thrown = $this->withoutLedger(fn() => $this->service->startFlow($this->actor(), $this->email()));

        self::assertInstanceOf(PDOException::class, $thrown, 'A missing table is not a retryable condition.');
        self::assertSame('42S02', $thrown->getCode());
    }

    public function testAnUnclassifiedStorageErrorDuringInspectPropagatesUnchanged(): void
    {
        $this->started();

        $thrown = $this->withoutLedger(fn() => $this->service->inspect($this->actor(), $this->email()));

        self::assertInstanceOf(PDOException::class, $thrown);
    }

    public function testAnUnclassifiedStorageErrorDuringLatestFlowPropagatesUnchanged(): void
    {
        $this->started();

        $thrown = $this->withoutLedger(fn() => $this->service->latestFlow($this->actor(), $this->email()));

        self::assertInstanceOf(PDOException::class, $thrown);
        self::assertSame('42S02', $thrown->getCode());
    }

    public function testAnUnclassifiedStorageErrorDuringTheLookupOfAnActorsScopesPropagatesUnchanged(): void
    {
        $this->started();
        $this->pdo->exec('RENAME TABLE `' . Tables::SCOPES . '` TO `scopes_away`');

        try {
            $thrown = null;

            try {
                $this->service->invalidateAllFor($this->actor());
            } catch (Throwable $exception) {
                $thrown = $exception;
            }
        } finally {
            $this->pdo->exec('RENAME TABLE `scopes_away` TO `' . Tables::SCOPES . '`');
        }

        self::assertInstanceOf(PDOException::class, $thrown);
    }

    public function testAnUnclassifiedStorageErrorDuringThePurgePropagatesUnchanged(): void
    {
        $purge = VerificationFactory::purgeFromPdo($this->pdo, new VerificationPolicyRegistry([Policies::email()]), $this->clock);

        $thrown = $this->withoutLedger(fn() => $purge->run(86400));

        self::assertInstanceOf(PDOException::class, $thrown);
    }

    public function testALockWaitTimeoutIsAClassifiedRetryableInfrastructureFailureThatKeepsItsCause(): void
    {
        $this->started();
        $holder = $this->holdScopeLocks();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $thrown = null;

        try {
            $this->service->startFlow($this->actor('42'), $this->email());
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $holder->rollBack();

        self::assertInstanceOf(VerificationInfrastructureException::class, $thrown);
        self::assertTrue($thrown->isRetryable(), 'The server rolled the statement back, so a rerun is meaningful.');
        $cause = $thrown->getPrevious();
        self::assertInstanceOf(PDOException::class, $cause);
        self::assertNotNull($cause->errorInfo);
        self::assertSame(1205, $cause->errorInfo[1]);
    }

    /**
     * By default the server rolls back only the statement that timed out, so inside the consumer's transaction the
     * earlier changes are still there and only the consumer can roll them back: the library must not call that a
     * failure to rerun, and must report it as it is.
     */
    public function testALockWaitTimeoutInsideTheConsumersTransactionIsNotReportedAsRetryable(): void
    {
        $this->started();
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS `consumer_work` (`id` INT PRIMARY KEY)');
        $holder = $this->holdScopeLocks();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->pdo->beginTransaction();
        $this->pdo->exec('INSERT INTO `consumer_work` (`id`) VALUES (1)');

        $thrown = null;

        try {
            $this->service->startFlow($this->actor('42'), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer);
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $stillOpen = $this->pdo->inTransaction();
        $kept = $stillOpen ? $this->pdo->query('SELECT COUNT(*) FROM `consumer_work`') : false;
        $keptRows = $kept === false ? null : (int) $kept->fetchColumn();
        $holder->rollBack();

        if ($stillOpen) {
            $this->pdo->rollBack();
        }

        $this->pdo->exec('DROP TABLE `consumer_work`');

        self::assertInstanceOf(PDOException::class, $thrown, 'It propagates unchanged: the consumer owns the transaction.');
        self::assertNotNull($thrown->errorInfo);
        self::assertSame(1205, $thrown->errorInfo[1]);
        self::assertTrue($stillOpen, 'The server rolled back the statement only; the consumer transaction is still open.');
        self::assertSame(1, $keptRows, 'The consumer\'s earlier change is still in the open transaction.');
    }

    /**
     * The built-in throttle as a consumer calls it, on a ledger another connection has locked as a whole
     * (`LOCK TABLES`, as a schema change does): its read takes no row lock, so only such a lock can make it wait.
     */
    private function askTheThrottleWhileTheLedgerIsLocked(): ?Throwable
    {
        $holder = IntegrationDatabase::connect();
        $holder->exec('LOCK TABLES `' . Tables::LEDGER . '` WRITE');
        $this->pdo->exec('SET SESSION lock_wait_timeout = 1');

        try {
            $this->throttle()->assertAllowed($this->actor()->type, $this->actor()->id, $this->email());

            return null;
        } catch (Throwable $exception) {
            return $exception;
        } finally {
            $holder->exec('UNLOCK TABLES');
        }
    }

    private function throttle(): TableBackedIssuanceThrottle
    {
        return new TableBackedIssuanceThrottle($this->pdo, $this->clock, new VerificationPolicyRegistry([Policies::email()]), new FlowRepository($this->pdo));
    }

    public function testALockWaitTimeoutOfTheBuiltInThrottleIsRetryableWhenNoTransactionIsOpen(): void
    {
        $this->started();

        $thrown = $this->askTheThrottleWhileTheLedgerIsLocked();

        self::assertInstanceOf(VerificationInfrastructureException::class, $thrown);
        self::assertTrue($thrown->isRetryable());
        $cause = $thrown->getPrevious();
        self::assertInstanceOf(PDOException::class, $cause);
        self::assertSame(1205, $cause->errorInfo[1] ?? null);
        $this->throttle()->assertAllowed($this->actor()->type, $this->actor()->id, $this->email());
    }

    public function testALockWaitTimeoutOfTheBuiltInThrottleInsideTheConsumersTransactionIsNotReportedAsRetryable(): void
    {
        $this->started();
        $this->pdo->beginTransaction();

        $thrown = $this->askTheThrottleWhileTheLedgerIsLocked();
        $stillOpen = $this->pdo->inTransaction();

        if ($stillOpen) {
            $this->pdo->rollBack();
        }

        self::assertInstanceOf(PDOException::class, $thrown, 'It propagates unchanged: the consumer owns the transaction.');
        self::assertSame(1205, $thrown->errorInfo[1] ?? null);
        self::assertTrue($stillOpen);
    }

    public function testAnotherStorageFailureOfTheBuiltInThrottleReachesTheCallerUnchanged(): void
    {
        $thrown = $this->withoutLedger(fn() => $this->throttle()->assertAllowed($this->actor()->type, $this->actor()->id, $this->email()));

        self::assertInstanceOf(PDOException::class, $thrown);
        self::assertSame(1146, $thrown->errorInfo[1] ?? null, 'The table does not exist.');
    }

    /**
     * A value the library never writes: the CHECK constraints refuse it, so the test removes them first, as an altered
     * schema would. The caller gets the library's own fault, not the error PHP raises for an unknown enum value.
     */
    public function testAnUnknownStoredStateIsALibraryFault(): void
    {
        $flow = $this->started();
        $this->pdo->exec('ALTER TABLE `' . Tables::LEDGER . '` DROP CONSTRAINT `chk_maa_verification_ledger_state`');
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . "` SET `state` = 'unheard_of', `active_slot` = NULL, `ended_at` = `created_at` WHERE `id` = " . $flow->value);

        self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->latestFlow($this->actor(), $this->email())), 'Reading one flow.');
        self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->startFlow($this->actor(), $this->email())), 'Reading the entries the cooldown counts.');
    }

    public function testAnUnknownStoredCodeKindIsALibraryFault(): void
    {
        $issued = $this->issued();
        $this->pdo->exec('ALTER TABLE `' . Tables::CODES . '` DROP CONSTRAINT `chk_maa_verification_codes_kind`');
        $this->pdo->exec('UPDATE `' . Tables::CODES . "` SET `kind` = 'smoke' WHERE `flow_id` = " . $issued->flowId->value);

        self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())));
    }
}
