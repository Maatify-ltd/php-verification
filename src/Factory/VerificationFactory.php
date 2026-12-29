<?php

declare(strict_types=1);

namespace Maatify\Verification\Factory;

use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Adapter\Pdo\TableBackedIssuanceThrottle;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Management\Repository\Pdo\ManagementQueryRepository;
use Maatify\Verification\Management\Service\VerificationManagementQuery;
use Maatify\Verification\Repository\Pdo\CodeRepository;
use Maatify\Verification\Repository\Pdo\Connection;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use Maatify\Verification\Repository\Pdo\ScopeRepository;
use Maatify\Verification\Service\CodeFingerprinter;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Service\PurgeExpiredCodes;
use Maatify\Verification\Service\ReadCacheAccess;
use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The supported way to create the services from one PDO connection.
 *
 * It builds every repository, the transaction runner and the default throttle on the SAME connection, so the
 * transaction the library opens (or the consumer's open one) is the one every statement and the throttle read run in.
 * It is plain construction: it holds no state, locates nothing and decides nothing.
 */
final class VerificationFactory
{
    /**
     * Builds the service on `$pdo`, ready to use. It runs no statement and opens no transaction.
     *
     * @param PDO $pdo The connection of the library; in `PDO::ERRMODE_EXCEPTION`. Repositories, runner and the default
     *     throttle all use it.
     * @param VerificationPolicyRegistry $policies The rules of every `(actor type, purpose)` pair you use; the
     *     operations that need a policy refuse any other pair.
     * @param HashKeyProviderInterface $keys Supplies the master keys that the code fingerprints are derived from.
     * @param ClockInterface $clock The engine's only source of time.
     * @param IssuanceThrottleInterface|null $throttle `null` selects the built-in table-backed throttle on `$pdo`.
     * @param LoggerInterface|null $logger Receives the failures the library handles or converts: the class of the
     *     exception, the operation and the flow id, never a code, a key or an actor id. `null` logs nothing.
     * @param int $maxDeadlockRetries Deadlock replays of a library-owned transaction, 0 to 3; the persistence
     *     package's runner refuses any other value when it is built here.
     * @param VerificationReadCacheInterface|null $cache The optional cache of `Cached` reads; `null` answers them from
     *     the database.
     * @param int $consumeReservationSeconds How long a `TransactionalConsume` reservation lasts, 1 to
     *     {@see CoreVerificationService::MAX_RESERVATION_SECONDS}.
     * @param int $readCacheTtlSeconds How long a cached view may be served, 1 to
     *     {@see CoreVerificationService::MAX_READ_CACHE_TTL_SECONDS}; unused without a cache.
     *
     * @throws InvalidValueException When `$pdo` is not in exception error mode or a length is out of range.
     * @throws \Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException When
     *     `$maxDeadlockRetries` is outside 0 to 3; the persistence package's exception, passed on unwrapped.
     */
    public static function fromPdo(
        PDO $pdo,
        VerificationPolicyRegistry $policies,
        HashKeyProviderInterface $keys,
        ClockInterface $clock,
        ?IssuanceThrottleInterface $throttle = null,
        ?LoggerInterface $logger = null,
        int $maxDeadlockRetries = 2,
        ?VerificationReadCacheInterface $cache = null,
        int $consumeReservationSeconds = 30,
        int $readCacheTtlSeconds = 30,
    ): CoreVerificationService {
        Connection::requireExceptionMode($pdo);

        if ($readCacheTtlSeconds < 1 || $readCacheTtlSeconds > CoreVerificationService::MAX_READ_CACHE_TTL_SECONDS) {
            throw new InvalidValueException('The read cache lifetime must be between 1 and ' . CoreVerificationService::MAX_READ_CACHE_TTL_SECONDS . ' seconds.');
        }

        $logger ??= new NullLogger();
        $flows = new FlowRepository($pdo);

        return new CoreVerificationService(
            $pdo,
            $policies,
            $clock,
            new ScopeRepository($pdo),
            $flows,
            new CodeRepository($pdo),
            new PdoTransactionRunner($pdo, $maxDeadlockRetries),
            new CodeFingerprinter($keys),
            $throttle ?? new TableBackedIssuanceThrottle($pdo, $clock, $policies, $flows),
            $cache === null ? null : new ReadCacheAccess($cache, $logger, $readCacheTtlSeconds),
            $cache,
            $consumeReservationSeconds,
            $logger,
        );
    }

    /**
     * Builds the management search on `$pdo`. It runs no statement and opens no transaction.
     *
     * @param PDO $pdo The connection of the library; in `PDO::ERRMODE_EXCEPTION`.
     * @param VerificationPolicyRegistry $policies The policies the service uses: they give each scope its guess
     *     budget.
     * @param ClockInterface $clock The search's only source of time; the same as the service's.
     *
     * @throws InvalidValueException When `$pdo` is not in exception error mode.
     */
    public static function managementFromPdo(
        PDO $pdo,
        VerificationPolicyRegistry $policies,
        ClockInterface $clock,
    ): VerificationManagementQuery {
        return new VerificationManagementQuery(new ManagementQueryRepository($pdo), $policies, $clock);
    }

    /**
     * Builds the periodic purge on `$pdo`; the host schedules its runs. It runs no statement and opens no transaction.
     *
     * @param PDO $pdo The connection of the library; in `PDO::ERRMODE_EXCEPTION`.
     * @param VerificationPolicyRegistry $policies The policies the service uses: their longest counting window is the
     *     shortest retention the purge accepts, so one that is missing here is not protected.
     * @param ClockInterface $clock The purge's only source of time; the same as the service's.
     * @param LoggerInterface|null $logger Receives the failures the purge converts: the class of the exception.
     *     `null` logs nothing.
     * @param int $batchSize Rows locked per batch, 1 to 1000.
     * @param int $maxBatches Batches per phase in one run, at least 1.
     * @param int $maxDeadlockRetries Deadlock replays of a transaction, 0 to 3; the persistence package's runner
     *     refuses any other value when it is built here.
     *
     * @throws InvalidValueException When `$pdo` is not in exception error mode, or a size is out of range.
     * @throws \Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException When
     *     `$maxDeadlockRetries` is outside 0 to 3; the persistence package's exception, passed on unwrapped.
     */
    public static function purgeFromPdo(
        PDO $pdo,
        VerificationPolicyRegistry $policies,
        ClockInterface $clock,
        ?LoggerInterface $logger = null,
        int $batchSize = 200,
        int $maxBatches = 50,
        int $maxDeadlockRetries = 2,
    ): PurgeExpiredCodes {
        Connection::requireExceptionMode($pdo);

        return new PurgeExpiredCodes(
            $pdo,
            $policies,
            $clock,
            new ScopeRepository($pdo),
            new FlowRepository($pdo),
            new PdoTransactionRunner($pdo, $maxDeadlockRetries),
            $logger ?? new NullLogger(),
            $batchSize,
            $maxBatches,
        );
    }
}
