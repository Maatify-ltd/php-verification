<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Engine\PurgeExpiredCodes;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Persistence\Tables;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Tests\Support\Policies;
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
        $purge = new PurgeExpiredCodes($this->pdo, new VerificationPolicyRegistry([Policies::email()]), $this->clock);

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
}
