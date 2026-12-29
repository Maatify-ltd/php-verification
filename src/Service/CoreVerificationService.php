<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use Closure;
use Maatify\Verification\Exception\VerificationInternalException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Service\CodeFingerprinter;
use Maatify\Verification\Contract\CacheInvalidationHandleInterface;
use Maatify\Verification\Service\CodeGenerator;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\ConsumptionNotReservedException;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\FlowExhaustedException;
use Maatify\Verification\Exception\FlowInvalidatedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\ReleaseNotAllowedException;
use Maatify\Verification\Exception\ReservationExpiredException;
use Maatify\Verification\Exception\ReservationSupersededException;
use Maatify\Verification\Exception\VerificationAttemptsExhaustedException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Exception\VerificationCodeExpiredException;
use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Repository\Pdo\CodeRepository;
use Maatify\Verification\Repository\Pdo\Connection;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use Maatify\Verification\DTO\FlowRowDTO;
use Maatify\Verification\Repository\Pdo\ScopeRepository;
use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\Exception\ScopeVanishedException;
use Maatify\Verification\Repository\Pdo\Timestamp;
use Maatify\Verification\Repository\Pdo\TransientFailure;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\DTO\IssueOutcomeInterface;
use Maatify\Verification\DTO\LatestFlowDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\DTO\StartOutcomeInterface;
use Maatify\Verification\DTO\VerificationSuccessDTO;
use Maatify\Verification\Adapter\NullThrottle;
use Maatify\Verification\Adapter\Pdo\TableBackedIssuanceThrottle;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Contract\ErasableIssuanceThrottleInterface;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\DTO\ErasureReportDTO;
use Maatify\Verification\DTO\InvalidationReportDTO;
use Maatify\Verification\Service\VerificationServiceInterface;
use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;

/**
 * The core engine: the twelve operations of {@see VerificationServiceInterface}, in both consume modes.
 *
 * Whatever starts, prepares, verifies, releases or invalidates a flow is decided under the scope lock, inside one
 * transaction per scope: the scope row is locked first (`startFlow` and `verify` create it if missing), then flow and
 * code rows are read, so operations on a scope are serialized and the lock order is fixed. The exception is a reserved
 * flow, whose row a consumer's open `finalizeConsumption` holds without the scope lock: `finalizeConsumption` and
 * `releaseConsumption` lock that row only, and `invalidateAllFor` does not simply wait for it with the scope locked
 * ({@see self::lockReservedFlows()}, {@see self::invalidatePurpose()}).
 *
 * A callback returns its verdict; refusals that must keep their effects (a failed guess charged to the budget, an
 * expired flow ended) are returned from the callback and thrown only after the commit, so a thrown refusal never
 * cancels its own count. Anything else that escapes a callback (database error, missing key, lock timeout) rolls back
 * everything of a library-owned transaction, with nothing charged and no raw code returned, and reaches the caller as
 * the failure it is: a retryable infrastructure error only for the classified cases of {@see self::classified()},
 * otherwise unchanged. A commit that fails is different: its work may have been applied or not, so nothing is assumed
 * about it; no raw code is returned and the failure reaches the caller. In the consumer's transaction the library
 * rolls nothing back: a deadlock or a snapshot conflict has already rolled the whole transaction back, but a lock wait
 * timeout rolls back only its statement, so it propagates unchanged and the consumer rolls its own transaction back.
 *
 * `TransactionalConsume`: `verify` reserves the flow (`consuming`, with a token, a bounded end and a budget mark) in
 * its own library transaction; the consumer calls `finalizeConsumption` inside its own transaction, which touches only
 * the flow's row, and `releaseConsumption` after a confirmed rollback. Nothing in the library learns the consumer's
 * commit outcome: the flow's row state is the only truth. Reservations that run out are ended as `consume_unconfirmed`
 * by the operations that hold the scope lock, never waiting for a row a consumer holds, and a successful reserved
 * consumption leaves a pending budget reset (the flow's budget mark) that the next write under the scope lock applies.
 *
 * Each operation reads the injected clock once and uses that instant throughout, the built-in throttle included. The
 * exceptions: `issue` is two operations (`startFlow`, then `materialize`), each with its own read, and releasing the
 * flow of a failed second one reads it again; `invalidateAllFor` reads it once per scope; a `Cached` `inspect` reads
 * it for the lookup and again when the database has to answer; and a transaction replayed after a deadlock or a
 * snapshot conflict reads it anew.
 */
final class CoreVerificationService implements VerificationServiceInterface
{
    /** How many times the library runs one transaction of its own that a purged scope or a snapshot conflict undid. */
    private const int MAX_RUNS = 3;

    /** The one name both preparation commands carry in failures and logs, so neither says which of them ran. */
    private const string PREPARATION = 'flow preparation';

    /** The longest reservation a consumer may configure, in seconds. */
    public const int MAX_RESERVATION_SECONDS = 3600;

    /** The longest lifetime of a cached `inspect` view a consumer may configure, in seconds. */
    public const int MAX_READ_CACHE_TTL_SECONDS = 300;

    /** The most flows an erasure deletes in one transaction. */
    private const int ERASE_BATCH = 100;

    /** Consecutive passes over a scope that deleted nothing because the rows were locked elsewhere, before erasure reports `Failed`. */
    private const int ERASE_STALLS = 3;

    /**
     * Takes already-built collaborators and orchestrates them. Building them on one connection is the job of
     * {@see \Maatify\Verification\Factory\VerificationFactory::fromPdo()}, the supported way to create the service.
     *
     * @param PDO $pdo The one connection the repositories, the transaction runner and the throttle were built on; in
     *                 `PDO::ERRMODE_EXCEPTION`. The service only asks it whether a transaction is open.
     * @param IssuanceThrottleInterface $throttle The throttle; the table-backed one is evaluated inside the transaction.
     * @param ReadCacheAccess|null $readCache The guarded door to the optional read cache; dropped after a commit that
     *                                       changes what `inspect` would show, and after erasure.
     * @param int $consumeReservationSeconds How long a `TransactionalConsume` reservation lasts, 1 to
     *                                       {@see self::MAX_RESERVATION_SECONDS}; never beyond the flow's own expiry.
     *
     * @throws InvalidValueException When `$pdo` is not in `PDO::ERRMODE_EXCEPTION` or the reservation length is out of range.
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly VerificationPolicyRegistry $policies,
        private readonly ClockInterface $clock,
        private readonly ScopeRepository $scopes,
        private readonly FlowRepository $flows,
        private readonly CodeRepository $codes,
        private readonly PdoTransactionRunner $runner,
        private readonly CodeFingerprinter $fingerprinter,
        private readonly IssuanceThrottleInterface $throttle,
        private readonly ?ReadCacheAccess $readCache = null,
        private readonly ?VerificationReadCacheInterface $cache = null,
        private readonly int $consumeReservationSeconds = 30,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        Connection::requireExceptionMode($pdo);

        if ($consumeReservationSeconds < 1 || $consumeReservationSeconds > self::MAX_RESERVATION_SECONDS) {
            throw new InvalidValueException('The reservation length must be between 1 and ' . self::MAX_RESERVATION_SECONDS . ' seconds.');
        }
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::startFlow()
     *
     * @throws VerificationInfrastructureException When the work was rolled back and can be rerun (a deadlock or a
     *     snapshot conflict, or a lock wait timeout in a library-owned transaction); retryable, nothing is kept.
     *     Inside the consumer's transaction a lock wait timeout rolls back only the statement, so it propagates as the
     *     original PDOException and the consumer rolls its own transaction back. Any other storage error propagates
     *     unchanged.
     */
    public function startFlow(
        ActorKey $actor,
        VerificationPurpose $purpose,
        IssueModeEnum $mode = IssueModeEnum::ReplaceActive,
        TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library,
    ): StartOutcomeInterface {
        $policy = $this->policies->get($actor->type, $purpose);
        $this->assertOwnership($ownership);

        if (!$this->throttle instanceof TableBackedIssuanceThrottle) {
            $this->callExternalThrottle($actor, $purpose);
        }

        try {
            $outcome = $this->transact(
                $ownership,
                'startFlow',
                fn(): StartOutcomeInterface => $this->start($actor, $purpose, $policy, $mode, $ownership),
            );
        } finally {
            $this->afterLibraryWrite($ownership, $actor, 'startFlow');
        }

        return $outcome instanceof StartOutcomeInterface ? $outcome : throw new VerificationInternalException('Unexpected start outcome.');
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::materialize()
     *
     * @throws VerificationInfrastructureException When the work was rolled back and can be rerun (a deadlock or a
     *     snapshot conflict, or a lock wait timeout in a library-owned transaction); retryable, nothing is kept. Any
     *     other storage error propagates unchanged. A key the provider cannot supply is a
     *     VerificationKeyUnavailableException.
     */
    public function materialize(FlowId $flowId): IssuedCode
    {
        return $this->prepare($flowId, true) ?? throw new VerificationInternalException('Unexpected materialize result.');
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::prepareWithoutCode()
     *
     * @throws ReservationSupersededException When a newer flow replaced it.
     * @throws ReservationExpiredException When it expired, no longer exists, or was released before it was prepared.
     * @throws FlowInvalidatedException When the consumer invalidated it.
     * @throws FlowExhaustedException When it used all of its attempts.
     * @throws FlowAlreadyMaterializedException When it was already prepared, with a code or without one, and has not
     *     ended in one of the states above.
     * @throws PolicyNotRegisteredException When no policy is registered for the flow's actor type and purpose.
     * @throws VerificationKeyUnavailableException When no fingerprint key is available.
     * @throws ActiveTransactionException Inside an open transaction.
     * @throws VerificationInfrastructureException When the work was rolled back and can be rerun (a deadlock or a
     *     snapshot conflict, or a lock wait timeout in a library-owned transaction); retryable, nothing is kept. Any
     *     other storage error propagates unchanged.
     */
    public function prepareWithoutCode(FlowId $flowId): void
    {
        $this->prepare($flowId, false);
    }

    /**
     * The one preparation path of both commands; `null` when the flow was prepared without a code.
     *
     * @param null|Closure(): void $onFailedCommit Called when the work was done and its commit then failed, whatever
     *                                             reached the database, before the failure reaches the caller.
     */
    private function prepare(FlowId $flowId, bool $withCode, ?Closure $onFailedCommit = null): ?IssuedCode
    {
        $this->assertOwnership(TransactionOwnershipEnum::Library);

        $scopeId = $this->beforeTheLock(self::PREPARATION, fn(): ?int => $this->flows->find($flowId->value)?->scopeId);

        if ($scopeId === null) {
            throw new ReservationExpiredException('The flow no longer exists.');
        }

        $onlyTheCommitIsLeft = false;
        $work = function () use ($flowId, $scopeId, $withCode, &$onlyTheCommitIsLeft): IssuedCode|Throwable|null {
            $prepared = $this->prepareUnderLock($flowId, $scopeId, $withCode);
            $onlyTheCommitIsLeft = true;

            return $prepared;
        };

        try {
            $result = $this->transact(TransactionOwnershipEnum::Library, self::PREPARATION, $work);
            $onlyTheCommitIsLeft = false;
        } finally {
            if ($onlyTheCommitIsLeft && $onFailedCommit !== null) {
                $onFailedCommit();
            }

            $this->afterFlowWrite($flowId->value, self::PREPARATION);
        }

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result === null || $result instanceof IssuedCode ? $result : throw new VerificationInternalException('Unexpected preparation result.');
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::issue()
     *
     * @throws VerificationInfrastructureException When a stage was rolled back and can be rerun (a deadlock or a
     *     snapshot conflict, or a lock wait timeout; both stages are library-owned); retryable. A failed start keeps
     *     nothing; a failed second stage keeps the start, which committed first, and the still `open` flow is released
     *     on a best-effort basis. A failed commit of the second stage is not classified: it propagates as the original
     *     PDOException, nothing is released, and the stage may have committed (the flow `active` with its code) or not
     *     (the flow `open` until it expires or is replaced). Any other storage error propagates unchanged. A key the
     *     provider cannot supply is a VerificationKeyUnavailableException.
     */
    public function issue(
        ActorKey $actor,
        VerificationPurpose $purpose,
        IssueModeEnum $mode = IssueModeEnum::ReplaceActive,
    ): IssueOutcomeInterface {
        $started = $this->startFlow($actor, $purpose, $mode);

        if (!$started instanceof StartedDTO) {
            return $started instanceof IssueOutcomeInterface ? $started : throw new VerificationInternalException('Unexpected start outcome.');
        }

        $commitFailed = false;
        $onFailedCommit = static function () use (&$commitFailed): void {
            $commitFailed = true;
        };

        try {
            return new IssuedDTO($this->prepare($started->flowId, true, $onFailedCommit) ?? throw new VerificationInternalException('Unexpected materialize result.'));
        } catch (Throwable $failure) {
            if ($commitFailed) {
                // A failed commit is no evidence that the connection can be used again, so nothing is cleaned up on it.
                $this->log('warning', 'The commit that issues a code failed; its flow is left as the database has it.', [
                    'flow_id' => $started->flowId->value,
                    'exception' => $failure::class,
                ]);
            } else {
                $this->releaseUnissued($started->flowId);
            }

            throw $failure;
        }
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::verify()
     *
     * @throws VerificationInfrastructureException When the work was rolled back and can be rerun (a deadlock or a
     *     snapshot conflict, or a lock wait timeout in a library-owned transaction); retryable, nothing is kept. Any
     *     other storage error propagates unchanged. A key the provider cannot supply is a
     *     VerificationKeyUnavailableException.
     */
    public function verify(
        ActorKey $actor,
        VerificationPurpose $purpose,
        #[SensitiveParameter]
        string $code,
        ?FlowId $flowId = null,
        ConsumeModeEnum $mode = ConsumeModeEnum::ImmediateConsume,
    ): VerificationSuccessDTO {
        $policy = $this->policies->get($actor->type, $purpose);
        $this->assertOwnership(TransactionOwnershipEnum::Library);

        try {
            $result = $this->transact(
                TransactionOwnershipEnum::Library,
                'verify',
                fn(): VerificationSuccessDTO|Throwable => $this->verifyUnderLock($actor, $purpose, $policy, $code, $flowId, $mode),
            );
        } finally {
            $this->afterLibraryWrite(TransactionOwnershipEnum::Library, $actor, 'verify');
        }

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result instanceof VerificationSuccessDTO ? $result : throw new VerificationInternalException('Unexpected verify result.');
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::inspect()
     *
     * `Cached` is served from the optional read cache when one is configured and the entry is there; on a miss, a
     * failure or without a cache it is the database read, which the contract allows: a cached view may only lag, never
     * differ in kind. Nothing but `inspect` reads the cache.
     *
     * @throws VerificationInfrastructureException On a deadlock, or a lock wait timeout while no transaction is open;
     *     retryable. Any other storage error propagates unchanged.
     */
    public function inspect(
        ActorKey $actor,
        VerificationPurpose $purpose,
        ReadConsistencyEnum $consistency = ReadConsistencyEnum::Fresh,
    ): FlowViewDTO {
        $policy = $this->policies->get($actor->type, $purpose);

        // Inside an open transaction on the library's connection the read sees that transaction's uncommitted writes
        // and its snapshot, which may predate a committed write and the invalidation that followed it. Neither may be
        // published to other readers, so such a read goes to the database and stores nothing.
        if ($consistency !== ReadConsistencyEnum::Cached || $this->readCache === null || $this->pdo->inTransaction()) {
            return $this->inspectFresh($actor, $purpose, $policy);
        }

        $hit = $this->readCache->lookup($actor, $purpose, $this->clock->now());

        if ($hit !== null) {
            return $hit;
        }

        // The generation is observed before the database is read, so an invalidation that lands during the read
        // makes the put below refuse the view and the entry is never refilled with a state older than the write.
        $token = $this->readCache->begin($actor);
        [$view, $cacheable] = $this->readView($actor, $purpose, $policy);

        if ($cacheable) {
            $this->readCache->store($token, $purpose, $view);
        }

        return $view;
    }

    private function inspectFresh(ActorKey $actor, VerificationPurpose $purpose, VerificationPolicy $policy): FlowViewDTO
    {
        return $this->readView($actor, $purpose, $policy)[0];
    }

    /**
     * The view read from the database, and whether it may be cached. A view that shows a reservation is not: the
     * reservation ends before the flow expires, and the view (which never exposes a reservation) carries nothing
     * the clock could re-read on a hit, so a cached copy would keep showing the flow after its reservation ended.
     *
     * @return array{FlowViewDTO, bool}
     */
    private function readView(ActorKey $actor, VerificationPurpose $purpose, VerificationPolicy $policy): array
    {
        try {
            $now = $this->clock->now();
            $scope = $this->scopes->find($actor, $purpose);

            if ($scope === null) {
                return [new FlowViewDTO([], false, null), true];
            }

            $live = [];
            $cacheable = true;

            $scope = $this->withPendingResetView($scope, $now);

            foreach ($this->flows->findLive($scope->id) as $flow) {
                if (self::isLiveAt($flow, $now)) {
                    $live[] = new LiveFlowDTO(new FlowId($flow->id), $flow->expiresAt, max(0, $flow->maxAttempts - $flow->flowAttempts));
                    $cacheable = $cacheable && $flow->state !== FlowStateEnum::Consuming;
                }
            }

            $entries = $this->flows->entriesSince($scope->id, Timestamp::windowStart($now, $policy->resendCooldownWindowSeconds));
            $startAllowedAt = Cooldown::startAllowedAt($policy, $entries);

            return [new FlowViewDTO(
                $live,
                GuessBudget::isExhausted($scope, $policy, $now),
                $startAllowedAt !== null && $startAllowedAt > $now ? $startAllowedAt : null,
            ), $cacheable];
        } catch (Throwable $exception) {
            throw $this->classified('inspect', $exception);
        }
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::latestFlow()
     *
     * @throws VerificationInfrastructureException On a deadlock, or a lock wait timeout while no transaction is open;
     *     retryable. Any other storage error propagates unchanged.
     */
    public function latestFlow(ActorKey $actor, VerificationPurpose $purpose): ?LatestFlowDTO
    {
        $this->policies->get($actor->type, $purpose);

        try {
            $now = $this->clock->now();
            $flow = $this->flows->findLatest($actor, $purpose);

            return $flow === null ? null : new LatestFlowDTO(
                new FlowId($flow->id),
                $flow->createdAt,
                $flow->expiresAt,
                max(0, $flow->maxAttempts - $flow->flowAttempts),
                self::isLiveAt($flow, $now),
            );
        } catch (Throwable $exception) {
            throw $this->classified('latestFlow', $exception);
        }
    }

    /**
     * Whether a read shows the flow as live at `$now`: its row is live, its time is not up, and a reservation it may
     * hold has not run out (a row past its time stays live in storage until an operation under the scope lock ends it).
     */
    private static function isLiveAt(FlowRowDTO $flow, DateTimeImmutable $now): bool
    {
        $reservationOver = $flow->state === FlowStateEnum::Consuming && $flow->consumeUntil !== null && $flow->consumeUntil <= $now;

        return $flow->state->isLive() && $flow->expiresAt > $now && !$reservationOver;
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::releaseIssuance()
     *
     * @throws VerificationInfrastructureException When the work was rolled back and can be rerun (a deadlock or a
     *     snapshot conflict, or a lock wait timeout in a library-owned transaction); retryable, nothing is kept.
     *     Inside the consumer's transaction a lock wait timeout rolls back only the statement, so it propagates as the
     *     original PDOException and the consumer rolls its own transaction back. Any other storage error propagates
     *     unchanged. A key the provider cannot supply is a VerificationKeyUnavailableException.
     */
    public function releaseIssuance(
        #[SensitiveParameter]
        IssuedCode $issued,
        TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library,
    ): bool {
        $this->assertOwnership($ownership);

        try {
            $owner = $this->beforeTheLock('releaseIssuance', fn(): ?array => $this->flows->ownerOf($issued->flowId->value));
            $result = $owner === null ? false : $this->transact(
                $ownership,
                'releaseIssuance',
                fn(): bool|Throwable => $this->releaseUnderLock($issued, new ActorKey(new ActorType($owner[0]), $owner[1]), new VerificationPurpose($owner[2])),
            );
        } finally {
            if ($ownership === TransactionOwnershipEnum::Library) {
                $this->afterFlowWrite($issued->flowId->value, 'releaseIssuance');
            }
        }

        if ($result instanceof Throwable) {
            throw $result;
        }

        return is_bool($result) ? $result : throw new VerificationInternalException('Unexpected release result.');
    }

    /**
     * Invalidates every live flow of the actor, `consuming` included, so no code is issued or accepted afterwards.
     *
     * Each scope is invalidated under its own lock; a scope that does not exist is not created. With `Library`
     * ownership every scope is its own committed transaction, so a failure part-way leaves the earlier scopes
     * invalidated; with `Consumer` ownership all of them join the consumer's transaction. How a reserved flow that a
     * consumer's open transaction holds is waited for is described at {@see self::invalidatePurpose()}. The read cache
     * is dropped after the commit, only with `Library` ownership: the library cannot know when a consumer's
     * transaction commits, so with `Consumer` ownership the consumer drops cached views itself. A failure part-way
     * attempts the drop too when an earlier scope committed or a commit's outcome is unknown (a lost commit answer
     * leaves the count at zero); only a confirmed rollback with no earlier invalidation skips it. No policy is needed:
     * invalidation must work even for a purpose that is no longer registered.
     *
     * @see \Maatify\Verification\Service\VerificationServiceInterface::invalidateAllFor()
     *
     * @throws ActiveTransactionException With `Library` ownership inside an open transaction.
     * @throws NoActiveTransactionException With `Consumer` ownership without an open transaction.
     * @throws VerificationInfrastructureException On a deadlock or a snapshot conflict, or a lock wait timeout in a
     *     library-owned transaction; retryable. A lock wait timeout inside the consumer's transaction, and any other
     *     storage error, propagates unchanged as the original PDOException.
     */
    public function invalidateAllFor(
        ActorKey $actor,
        ?VerificationPurpose $purpose = null,
        TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library,
    ): InvalidationReportDTO {
        $this->assertOwnership($ownership);

        try {
            // A scope that does not exist is not locked: that would lock the gap where other scopes are inserted.
            $purposes = match (true) {
                $purpose === null => $this->scopes->purposesOf($actor),
                $this->scopes->find($actor, $purpose) === null => [],
                default => [$purpose],
            };
        } catch (Throwable $exception) {
            throw $this->classified('invalidateAllFor', $exception);
        }

        $invalidated = 0;

        try {
            if ($ownership === TransactionOwnershipEnum::Consumer) {
                $this->transact($ownership, 'invalidateAllFor', fn() => $this->lockReservedFlows($actor, $purposes));
            }

            foreach ($purposes as $each) {
                $invalidated += $this->invalidatePurpose($actor, $each, $ownership);
            }
        } catch (Throwable $failure) {
            // Scopes already committed stay invalidated, so the drop is attempted even though a later scope failed,
            // whatever that failure is. A count of zero does not prove that nothing committed: a commit whose answer
            // was lost leaves it unchanged though the scope may be invalidated, so an unknown outcome attempts the
            // drop too (harmless for an unchanged view). Only a confirmed rollback (the retryable infrastructure
            // error, raised when nothing is left half-done) with no earlier invalidation skips it. The attempt does
            // not guarantee the drop: a failing cache is logged. Nothing is rerun, and the original failure is the
            // one the caller sees.
            $rolledBack = $failure instanceof VerificationInfrastructureException && $failure->isRetryable();

            if (($invalidated > 0 || !$rolledBack) && $ownership === TransactionOwnershipEnum::Library && $this->cache !== null) {
                $this->dropCache($actor, 'invalidateAllFor');
            }

            throw $failure;
        }

        $cacheFailed = false;

        if ($invalidated > 0 && $ownership === TransactionOwnershipEnum::Library && $this->cache !== null) {
            $cacheFailed = $this->dropCache($actor, 'invalidateAllFor') === ErasureStatusEnum::Failed;
        }

        return new InvalidationReportDTO($invalidated, $cacheFailed);
    }

    /**
     * Erases every verification record of the actor, per scope under its lock, in batches that skip rows another
     * transaction has locked.
     *
     * Idempotent and safe to rerun. A scope row that a consumer holds locked is waited for up to the connection's lock
     * timeout (a retryable infrastructure error then, to rerun). Flow rows locked by a consumer are skipped and tried
     * again by the next pass; when they stay locked the report's `database` is `Failed` and the rows remain until a
     * rerun. The passes page forward by id, so locked rows never hide eligible rows behind them. The built-in throttle
     * keeps its data in the library's tables and `NullThrottle` keeps none, so both are `NotApplicable`; a replacement
     * throttle is asked through `ErasableIssuanceThrottleInterface` and is `NotErasable` without it. The cache is
     * dropped after the database is clear, and also when a batch fails part-way: the scopes already erased stay
     * erased, so a drop of their views is attempted before the original failure propagates.
     *
     * @see \Maatify\Verification\Service\VerificationServiceInterface::eraseActor()
     *
     * @throws ActiveTransactionException Inside an open transaction.
     * @throws VerificationInfrastructureException When the work was rolled back and can be rerun (a deadlock or a
     *     snapshot conflict, or a lock wait timeout in a library-owned transaction); retryable, progress already made
     *     stays. Any other storage error propagates unchanged.
     */
    public function eraseActor(ActorKey $actor): ErasureReportDTO
    {
        $this->assertOwnership(TransactionOwnershipEnum::Library);

        try {
            $scopeIds = $this->scopes->idsOf($actor);
        } catch (Throwable $exception) {
            throw $this->classified('eraseActor', $exception);
        }

        $database = ErasureStatusEnum::Erased;

        try {
            foreach ($scopeIds as $scopeId) {
                $stalls = 0;

                while (true) {
                    [$deleted, $gone] = $this->erasePass($scopeId);

                    if ($gone) {
                        break;
                    }

                    $stalls = $deleted === 0 ? $stalls + 1 : 0;

                    if ($stalls >= self::ERASE_STALLS) {
                        $database = ErasureStatusEnum::Failed;

                        break;
                    }
                }
            }
        } catch (Throwable $failure) {
            // Every batch commits on its own, so what was erased before the failure (an earlier scope, or a batch
            // whose answer was lost) stays erased: a drop of its cached views is attempted too. The drop logs and
            // swallows its own failure, so the original failure is the one the caller sees.
            $this->dropCacheForErasure($actor);

            throw $failure;
        }

        return new ErasureReportDTO($database, $this->dropCacheForErasure($actor), $this->eraseThrottle($actor));
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::finalizeConsumption()
     *
     * @throws VerificationInfrastructureException On a deadlock or a snapshot conflict (the server rolled the whole
     *     transaction back); retryable, the consumer starts a new transaction.
     * @throws PDOException A lock wait timeout (it rolls back only its statement, so the consumer's transaction is
     *     still open and the consumer must roll it back) and any other storage error, unchanged.
     */
    public function finalizeConsumption(
        #[SensitiveParameter]
        ConsumeReservation $reservation,
    ): CacheInvalidationHandleInterface {
        $this->assertOwnership(TransactionOwnershipEnum::Consumer);

        $result = $this->transact(
            TransactionOwnershipEnum::Consumer,
            'finalizeConsumption',
            function () use ($reservation): CacheInvalidationHandleInterface|Throwable {
                $now = $this->clock->now();

                if (!$this->flows->finalize($reservation->flowId->value, $reservation->token(), $now)) {
                    return new ConsumptionNotReservedException('The reservation is no longer valid.');
                }

                $owner = $this->cache === null ? null : $this->flows->ownerOf($reservation->flowId->value);
                $actor = $owner === null ? null : new ActorKey(new ActorType($owner[0]), $owner[1]);

                return new ReservationCacheHandle($this->cache, $actor, $this->logger);
            },
        );

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result instanceof CacheInvalidationHandleInterface ? $result : throw new VerificationInternalException('Unexpected finalize result.');
    }

    /**
     * @see \Maatify\Verification\Service\VerificationServiceInterface::releaseConsumption()
     *
     * @throws VerificationInfrastructureException On a deadlock, a snapshot conflict or a lock wait timeout (the
     *     library-owned transaction was rolled back); retryable, nothing is restored. Any other storage error
     *     propagates unchanged.
     */
    public function releaseConsumption(
        #[SensitiveParameter]
        ConsumeReservation $reservation,
    ): bool {
        $this->assertOwnership(TransactionOwnershipEnum::Library);

        try {
            $restored = $this->transact(
                TransactionOwnershipEnum::Library,
                'releaseConsumption',
                function () use ($reservation): bool {
                    // Skip a row another transaction holds: a consumer that ran `finalize` and has not ended its
                    // transaction holds it, and the answer then is "not restored", without waiting.
                    if ($this->flows->findForUpdateSkipLocked($reservation->flowId->value) === null) {
                        return false;
                    }

                    return $this->flows->restore($reservation->flowId->value, $reservation->token(), $this->clock->now());
                },
            );
        } finally {
            $this->afterFlowWrite($reservation->flowId->value, 'releaseConsumption');
        }

        return $restored === true;
    }

    /**
     * Reserves a verified flow for a consumer's transaction: no budget write and no attempt charged, because a
     * successful check is not a guess. The reservation never outlives the flow itself.
     */
    private function reserve(ScopeRowDTO $scope, FlowRowDTO $flow, DateTimeImmutable $now): VerificationSuccessDTO
    {
        $until = Timestamp::shifted($now, $this->consumeReservationSeconds);
        $until = $until > $flow->expiresAt ? $flow->expiresAt : $until;
        $token = bin2hex(random_bytes(24));

        if (!$this->flows->reserve($flow->id, $token, $until, $scope->failureTotal)) {
            throw new VerificationInternalException('An active flow under the scope lock could not be reserved.');
        }

        $id = new FlowId($flow->id);

        return new VerificationSuccessDTO($id, new ConsumeReservation($id, $token, $until));
    }

    /**
     * Applies the pending budget reset left by reserved consumptions that committed: the base rises to the highest
     * budget mark of a `consumed` flow, so failures recorded after the reservation stay counted, and the budget window
     * restarts at this instant when any such failure remains and is cleared when none does. Idempotent: once the base
     * has reached the mark nothing is written and the window is never restarted again. Runs under the scope lock,
     * before the budget is read or written, in `verify` and `start`.
     */
    private function withPendingReset(ScopeRowDTO $scope, DateTimeImmutable $now): ScopeRowDTO
    {
        $reset = $this->withPendingResetView($scope, $now);

        if ($reset->failureBase !== $scope->failureBase) {
            $this->scopes->writeBudget($scope->id, $reset->failureTotal, $reset->failureBase, $reset->failureWindowStartedAt);
        }

        return $reset;
    }

    /**
     * The scope as it reads once the pending budget reset is applied at `$now`, without writing it. The one place
     * the rule lives: `withPendingReset` persists this view and `inspect` only reads it.
     */
    private function withPendingResetView(ScopeRowDTO $scope, DateTimeImmutable $now): ScopeRowDTO
    {
        $mark = $this->flows->highestConsumedMark($scope->id);

        if ($mark === null || $mark <= $scope->failureBase) {
            return $scope;
        }

        $base = min($mark, $scope->failureTotal);

        return new ScopeRowDTO(
            $scope->id,
            $scope->actorType,
            $scope->actorId,
            $scope->purpose,
            $scope->latestFlowId,
            $scope->failureTotal,
            $base,
            $scope->failureTotal > $base ? $now : null,
            $scope->createdAt,
        );
    }

    /**
     * Reads and locks a flow row, except a reserved one: a `consuming` flow's row may be held by a consumer's
     * pending finalize, so it is returned from a plain read and never waited for. Called with the scope lock held,
     * under which a flow cannot become reserved.
     */
    private function lockUnlessReserved(int $flowId): ?FlowRowDTO
    {
        $flow = $this->flows->find($flowId);

        if ($flow === null || $flow->state === FlowStateEnum::Consuming) {
            return $flow;
        }

        return $this->flows->findForUpdate($flowId);
    }

    /**
     * Locks the actor's reserved flows before any scope, waiting for each. A consumer that finalized one holds its row and
     * may need the scope next, so to wait for that row with the scope locked is a deadlock. In the consumer's transaction
     * a lock cannot be let go, so the rows come first there.
     *
     * @param list<VerificationPurpose> $purposes
     */
    private function lockReservedFlows(ActorKey $actor, array $purposes): void
    {
        $reserved = [];

        foreach ($purposes as $purpose) {
            $scope = $this->scopes->find($actor, $purpose);

            foreach ($scope === null ? [] : $this->flows->findLive($scope->id) as $flow) {
                if ($flow->state === FlowStateEnum::Consuming) {
                    $reserved[] = $flow->id;
                }
            }
        }

        sort($reserved);

        foreach ($reserved as $flowId) {
            $this->flows->findForUpdate($flowId);
        }
    }

    /**
     * Invalidates one scope. In a transaction of the library's own, a flow whose row a consumer holds is not waited for
     * with the scope locked ({@see self::lockReservedFlows()}): the scope is let go, the row is waited for alone, and the
     * scope is visited again. The last visit waits under the lock, so a row that is always held cannot postpone it for
     * ever.
     */
    private function invalidatePurpose(ActorKey $actor, VerificationPurpose $purpose, TransactionOwnershipEnum $ownership): int
    {
        for ($visit = 1; true; ++$visit) {
            $wait = $ownership === TransactionOwnershipEnum::Consumer || $visit === self::MAX_RUNS;
            $outcome = $this->transact($ownership, 'invalidateAllFor', fn(): int|FlowId => $this->invalidateScope($actor, $purpose, $wait));

            if (is_int($outcome)) {
                return $outcome;
            }

            $held = $outcome instanceof FlowId ? $outcome->value : throw new VerificationInternalException('Unexpected invalidation outcome.');
            $this->transact($ownership, 'invalidateAllFor', fn(): ?FlowRowDTO => $this->flows->findForUpdate($held));
        }
    }

    /**
     * Whether plain reads miss the scope's newest flow. In the consumer's transaction the snapshot can be older than the
     * scope's lock. The locked row is always current: when it names a newer flow than the snapshot does, only that pointer
     * leads to the flow, and it is the live one if any is.
     */
    private function snapshotMissesNewestFlow(ScopeRowDTO $locked, ActorKey $actor, VerificationPurpose $purpose): bool
    {
        return $locked->latestFlowId !== $this->scopes->find($actor, $purpose)?->latestFlowId;
    }

    /**
     * @param bool $wait Wait for a flow row another transaction holds; otherwise change nothing and return that flow.
     *
     * @return int|FlowId The number of flows invalidated, or the live flow whose row is held.
     */
    private function invalidateScope(ActorKey $actor, VerificationPurpose $purpose, bool $wait): int|FlowId
    {
        $scope = $this->scopes->lockExisting($actor, $purpose);

        if ($scope === null) {
            return 0;
        }

        $live = array_map(static fn(FlowRowDTO $flow): int => $flow->id, $this->flows->findLive($scope->id));

        if ($scope->latestFlowId !== null && $this->snapshotMissesNewestFlow($scope, $actor, $purpose)) {
            $live[] = $scope->latestFlowId;
        }

        if (!$wait) {
            foreach ($live as $flowId) {
                if ($this->flows->findForUpdateSkipLocked($flowId) === null) {
                    return new FlowId($flowId);
                }
            }
        }

        $now = $this->clock->now();
        $count = 0;

        foreach ($live as $flowId) {
            if ($this->flows->invalidate($flowId, $now)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * One pass over a scope: batches, each in its own transaction under the scope lock, paging forward by id so
     * rows deferred because another transaction holds them are passed over, not re-read. Ends when no candidate is
     * left above the cursor.
     *
     * @return array{int, bool} The flows deleted by the pass, and whether the scope row itself is gone.
     */
    private function erasePass(int $scopeId): array
    {
        $deletedInPass = 0;
        $cursor = 0;

        while (true) {
            $candidates = $this->beforeTheLock('eraseActor', fn(): array => $this->flows->idsOf($scopeId, $cursor, self::ERASE_BATCH));
            $result = $this->transact(TransactionOwnershipEnum::Library, 'eraseActor', fn(): array => $this->eraseScopeBatch($scopeId, $candidates));

            if (!is_array($result) || count($result) !== 2 || !is_int($result[0]) || !is_bool($result[1])) {
                throw new VerificationInternalException('Unexpected erase batch result.');
            }

            [$deleted, $gone] = $result;
            $deletedInPass += $deleted;

            if ($gone || count($candidates) < self::ERASE_BATCH) {
                return [$deletedInPass, $gone];
            }

            $cursor = max($candidates);
        }
    }

    /**
     * One batch of erasing a scope under its lock.
     *
     * The scope row is deleted only by a batch that also holds its unique key. A request that is waiting for the row
     * holds that key; the batch then leaves the row, and a later pass takes its turn after that request. The key is
     * tried before the first plain read, which would open the snapshot and can make a later lock fail.
     *
     * @param list<int> $candidates The flows to erase, read before the transaction.
     *
     * @return array{int, bool} The flows deleted, and whether the scope row itself is gone.
     */
    private function eraseScopeBatch(int $scopeId, array $candidates): array
    {
        $scope = $this->scopes->lockById($scopeId);

        if ($scope === null) {
            return [0, true];
        }

        $deletable = $this->scopes->lockKeyOf($scope);
        [$deleted] = $this->flows->deleteWithCodes($this->flows->lockFlows($candidates, endedOnly: false));

        return [$deleted, $deletable && $this->flows->countFor($scopeId) === 0 && $this->scopes->delete($scopeId)];
    }

    /**
     * Drops the actor's cached views after a write the library committed itself: in a `finally`, so a commit whose
     * outcome is unknown is covered too. With `Consumer` ownership the consumer's commit is not the library's to see,
     * so the consumer drops the views itself.
     */
    private function afterLibraryWrite(TransactionOwnershipEnum $ownership, ActorKey $actor, string $operation): void
    {
        if ($this->cache !== null && $ownership === TransactionOwnershipEnum::Library) {
            $this->dropCache($actor, $operation);
        }
    }

    /** The same drop for an operation that knows the flow and not the actor; the owner is one plain read. */
    private function afterFlowWrite(int $flowId, string $operation): void
    {
        if ($this->cache === null) {
            return;
        }

        try {
            $owner = $this->flows->ownerOf($flowId);
        } catch (Throwable $exception) {
            // Runs after the primary work is final (committed, or already failing): whatever this lookup raises is
            // logged by class and must not replace the committed result or the primary error.
            $this->logLateFailure('Could not find the actor of a flow to drop its cached views; the cache lifetime bounds the staleness.', $operation, $exception);

            return;
        }

        if ($owner !== null) {
            $this->dropCache(new ActorKey(new ActorType($owner[0]), $owner[1]), $operation);
        }
    }

    /**
     * Drops the actor's cached views and says how it went: `NotApplicable` without a cache, `Failed` when the cache
     * raised anything. It never throws.
     */
    private function dropCache(ActorKey $actor, string $operation): ErasureStatusEnum
    {
        if ($this->cache === null) {
            return ErasureStatusEnum::NotApplicable;
        }

        try {
            $this->cache->invalidateActor($actor);

            return ErasureStatusEnum::Erased;
        } catch (Throwable $exception) {
            // The drop runs after the write it follows is final, often in a `finally`: a cache that fails in any way
            // (a backend outage, or a defect in the cache itself) must not turn a committed verification into an
            // exception nor replace the error being propagated. It is logged by class (a defect at error level),
            // reported as `Failed` where the caller reports it, and the cache lifetime bounds the staleness.
            $this->logLateFailure('Could not drop the cached views of an actor; the cache lifetime bounds the staleness.', $operation, $exception);

            return ErasureStatusEnum::Failed;
        }
    }

    private function dropCacheForErasure(ActorKey $actor): ErasureStatusEnum
    {
        return $this->dropCache($actor, 'eraseActor');
    }

    /**
     * Erases what a replacement throttle holds for the actor and says how it went; it never throws. The built-in
     * throttle keeps its data in the library's tables and {@see NullThrottle} keeps none, so for them there is nothing
     * to erase.
     */
    private function eraseThrottle(ActorKey $actor): ErasureStatusEnum
    {
        if ($this->throttle instanceof TableBackedIssuanceThrottle || $this->throttle instanceof NullThrottle) {
            return ErasureStatusEnum::NotApplicable;
        }

        if (!$this->throttle instanceof ErasableIssuanceThrottleInterface) {
            return ErasureStatusEnum::NotErasable;
        }

        try {
            $this->throttle->eraseActor($actor->type, $actor->id);

            return ErasureStatusEnum::Erased;
        } catch (Throwable $exception) {
            // The rows of the erasure are already deleted: a failing throttle of any kind is reported as `Failed`
            // (a rerun retries it) instead of discarding the report of what was erased.
            $this->logLateFailure('The issuance throttle could not erase an actor; the erasure can be retried.', 'eraseActor', $exception);

            return ErasureStatusEnum::Failed;
        }
    }

    /**
     * Logs a failure of a step that runs after the work it follows is final. An infrastructure failure is the
     * expected outage (warning); anything else is a defect in a collaborator and is logged at error level, never hidden.
     */
    private function logLateFailure(string $message, string $operation, Throwable $exception): void
    {
        $context = ['operation' => $operation, 'exception' => $exception::class];

        $this->log($exception instanceof VerificationInfrastructureException ? 'warning' : 'error', $message, $context);
    }

    /**
     * The decision of `startFlow` under the scope lock.
     *
     * What is past its time is ended first. Then the answers come in a fixed order: the cooldown, the built-in
     * throttle, the live flow. The first and the last are returned, so what was ended is committed with them; the
     * throttle's refusal is thrown, so a library-owned transaction rolls that back too. A live flow is replaced only
     * with `ReplaceActive`, and never while it is reserved.
     *
     * @throws \Maatify\Verification\Exception\VerificationRateLimitedException When the built-in throttle refuses.
     */
    private function start(ActorKey $actor, VerificationPurpose $purpose, VerificationPolicy $policy, IssueModeEnum $mode, TransactionOwnershipEnum $ownership): StartOutcomeInterface
    {
        $now = $this->clock->now();
        $scope = $this->scopes->lock($actor, $purpose, $now);
        $this->flows->endDueReservations($scope->id, $now);
        $this->withPendingReset($scope, $now);

        $live = [];

        foreach ($this->flows->findLive($scope->id) as $flow) {
            // A reserved flow is never updated here: its row may be held by a consumer's pending finalize, and a
            // reservation that ran out was already ended above unless that consumer holds it.
            if ($flow->state !== FlowStateEnum::Consuming && $flow->expiresAt <= $now && $this->flows->end($flow->id, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Expired, $now)) {
                continue;
            }

            $live[] = $flow;
        }

        $entries = $this->flows->entriesSince($scope->id, Timestamp::windowStart($now, $policy->resendCooldownWindowSeconds));
        $wait = Cooldown::secondsUntil(Cooldown::startAllowedAt($policy, $entries), $now);

        if ($wait > 0) {
            return new CooldownActiveDTO($wait, $live === [] ? null : new FlowId($live[0]->id));
        }

        if ($this->throttle instanceof TableBackedIssuanceThrottle) {
            $this->throttle->assertAllowedAt($actor->type, $actor->id, $purpose, $now);
        }

        // The reads above can miss a flow that another session started. It holds the slot unless it has ended since; when
        // its row is held, a consumer is ending its reservation, and that flow is not replaced either.
        if ($ownership === TransactionOwnershipEnum::Consumer && $scope->latestFlowId !== null && $this->snapshotMissesNewestFlow($scope, $actor, $purpose)) {
            $newest = $this->flows->findForUpdateSkipLocked($scope->latestFlowId);

            if ($newest === null || $newest->endedAt === null) {
                return new AlreadyActiveDTO(new FlowId($scope->latestFlowId));
            }
        }

        if ($live !== []) {
            if ($mode === IssueModeEnum::OnlyIfNoActive) {
                return new AlreadyActiveDTO(new FlowId($live[0]->id));
            }

            $oldest = $live[0];

            if ($oldest->state === FlowStateEnum::Consuming || !$this->flows->end($oldest->id, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Superseded, $now)) {
                return new AlreadyActiveDTO(new FlowId($oldest->id));
            }
        }

        $expiresAt = Timestamp::shifted($now, $policy->ttlSeconds);
        $flowId = $this->flows->insertOpen($scope->id, $now, $expiresAt, $policy->maxAttempts, $scope->latestFlowId);
        $this->scopes->setLatestFlow($scope->id, $flowId);

        return new StartedDTO(new FlowId($flowId), $expiresAt);
    }

    /**
     * Reads which scope a flow belongs to, which never changes, before the transaction that locks it. Read inside it,
     * before the lock, it would open the transaction's snapshot too early: what another session committed while this one
     * waited for the lock would then be missing from the plain reads that follow, and with `innodb_snapshot_isolation`
     * on, the lock itself would be refused as a snapshot conflict.
     *
     * @template T
     *
     * @param Closure(): T $read
     *
     * @return T
     */
    private function beforeTheLock(string $operation, Closure $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $exception) {
            throw $this->classified($operation, $exception);
        }
    }

    /**
     * Prepares an `open` flow once, with a code or without one, doing the same work in the same order for both: the
     * same locks, checks, key requests and fingerprint, one inserted row and one update of the flow.
     *
     * Without a code the inserted row holds random bytes and the flow stays `open` with no `code_id`. That state is
     * what refuses every input and any later issuance ({@see self::verifyUnderLock()} accepts a stored code only for
     * an `active` flow); the random value only makes the comparison real work. "Already prepared" is therefore the
     * existence of the row, and it is decided before the flow's time and attempts, so a repeat gets the same answer
     * whichever command prepared the flow.
     *
     * @return IssuedCode|Throwable|null The issued code, the refusal to throw after the commit, or `null` when the flow
     *     was prepared without a code.
     */
    private function prepareUnderLock(FlowId $flowId, int $scopeId, bool $withCode): IssuedCode|Throwable|null
    {
        $scope = $this->scopes->lockById($scopeId);
        $flow = $scope === null ? null : $this->lockUnlessReserved($flowId->value);

        if ($scope === null || $flow === null) {
            return new ReservationExpiredException('The flow no longer exists.');
        }

        $now = $this->clock->now();
        $prepared = $this->codes->findByFlow($flow->id) !== null;

        if ($flow->state !== FlowStateEnum::Open) {
            return $this->refusalForNonOpen($flow);
        }

        if ($prepared) {
            return self::alreadyPrepared();
        }

        if ($flow->expiresAt <= $now) {
            $this->flows->end($flow->id, [FlowStateEnum::Open], FlowStateEnum::Expired, $now);

            return new ReservationExpiredException('The flow expired before it was prepared.');
        }

        if ($flow->flowAttempts >= $flow->maxAttempts) {
            $this->flows->end($flow->id, [FlowStateEnum::Open], FlowStateEnum::Exhausted, $now);

            return new FlowExhaustedException('The flow used all of its attempts.');
        }

        $actor = new ActorKey(new ActorType($scope->actorType), $scope->actorId);
        $purpose = new VerificationPurpose($scope->purpose);
        $policy = $this->policies->get($actor->type, $purpose);

        $keyVersion = $this->fingerprinter->currentKeyVersion();
        $raw = CodeGenerator::generate($policy->codeKind, $policy->codeLength);
        $fingerprint = $this->fingerprinter->fingerprint($actor, $purpose, $flow->id, $policy->codeKind, $keyVersion, $raw);

        $unissued = random_bytes(CodeFingerprinter::LENGTH);
        $codeId = $this->codes->insert($flow->id, $withCode ? $fingerprint : $unissued, $policy->codeKind, $keyVersion, $now, $flow->expiresAt);

        if (!$withCode) {
            $this->flows->keepOpen($flow->id);

            return null;
        }

        if (!$this->flows->activate($flow->id, $codeId)) {
            throw new VerificationInternalException('An open flow under the scope lock could not become active.');
        }

        return new IssuedCode($flowId, $raw, $policy->codeKind, $flow->expiresAt, $fingerprint);
    }

    /**
     * What a preparation answers for a flow that is no longer `open`. One that was replaced, invalidated, expired or
     * exhausted gets the refusal of that state, and one released before a code was issued counts as expired. Any
     * other, an `active`, reserved or consumed one included, was already prepared.
     */
    private function refusalForNonOpen(FlowRowDTO $flow): Throwable
    {
        if ($flow->state === FlowStateEnum::Released && $flow->codeId === null) {
            return new ReservationExpiredException('The flow was released before a code was issued.');
        }

        return match ($flow->state) {
            FlowStateEnum::Superseded => new ReservationSupersededException('A newer flow replaced this one.'),
            FlowStateEnum::Invalidated => new FlowInvalidatedException('The flow was invalidated.'),
            FlowStateEnum::Expired => new ReservationExpiredException('The flow expired.'),
            FlowStateEnum::Exhausted => new FlowExhaustedException('The flow used all of its attempts.'),
            default => self::alreadyPrepared(),
        };
    }

    /** One refusal for a flow prepared by either command; it does not say which. */
    private static function alreadyPrepared(): FlowAlreadyMaterializedException
    {
        return new FlowAlreadyMaterializedException('The flow was already prepared.');
    }

    /**
     * The decision of `verify` under the scope lock. A refusal is returned, not thrown, so that its charge is
     * committed; the caller throws it afterwards.
     *
     * An exhausted budget refuses before anything is compared and charges nothing more. Every other refusal pays for
     * one fingerprint comparison, against the flow's stored row or against nothing, and charges the budget once; only
     * a wrong code for an `open` or `active` flow also costs that flow an attempt.
     */
    private function verifyUnderLock(
        ActorKey $actor,
        VerificationPurpose $purpose,
        VerificationPolicy $policy,
        #[SensitiveParameter]
        string $code,
        ?FlowId $flowId,
        ConsumeModeEnum $mode,
    ): VerificationSuccessDTO|Throwable {
        $now = $this->clock->now();
        $scope = $this->scopes->lock($actor, $purpose, $now);
        $this->flows->endDueReservations($scope->id, $now);
        $scope = $this->withPendingReset($scope, $now);

        if (GuessBudget::isExhausted($scope, $policy, $now)) {
            return new VerificationBudgetExhaustedException(GuessBudget::retryAfterSeconds($scope, $policy, $now));
        }

        $flow = $this->selectFlow($scope, $flowId);

        if ($flow === null || !$flow->state->isLive()) {
            $this->compareAgainstNothing($actor, $purpose, $policy, $code);

            return $this->chargeFailure($scope, $policy, $now, $this->refusalForUnusable($flow));
        }

        if ($flow->state === FlowStateEnum::Consuming) {
            $this->compareAgainstNothing($actor, $purpose, $policy, $code);

            return $this->chargeFailure($scope, $policy, $now, new InvalidVerificationCodeException('The code is not valid.'));
        }

        if ($flow->expiresAt <= $now) {
            $this->flows->end($flow->id, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Expired, $now);
            $this->compareAgainstNothing($actor, $purpose, $policy, $code);

            return $this->chargeFailure($scope, $policy, $now, new VerificationCodeExpiredException('The code has expired.'));
        }

        if ($flow->flowAttempts >= $flow->maxAttempts) {
            $this->flows->end($flow->id, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Exhausted, $now);
            $this->compareAgainstNothing($actor, $purpose, $policy, $code);

            return $this->chargeFailure($scope, $policy, $now, new VerificationAttemptsExhaustedException('No attempts remain.'));
        }

        // A prepared flow has a stored row whether or not a code was issued for it, and both are compared under that
        // row's own key version, so a rotation or a missing old key treats them alike. A flow that is not prepared
        // yet has no row and pays for a comparison against nothing. Whatever the comparison says, only the stored
        // code of an `active` flow is accepted.
        $stored = $this->codes->findByFlow($flow->id);

        if ($stored === null) {
            $equal = $this->compareAgainstNothing($actor, $purpose, $policy, $code);
        } else {
            $candidate = $this->fingerprinter->fingerprint($actor, $purpose, $flow->id, $stored->kind, $stored->keyVersion, $code);
            $equal = hash_equals($stored->fingerprint, $candidate);
        }

        $matches = $equal && $stored !== null && $flow->state === FlowStateEnum::Active;

        if ($matches && $mode === ConsumeModeEnum::TransactionalConsume) {
            return $this->reserve($scope, $flow, $now);
        }

        if ($matches) {
            if ($policy->eligibilityNeutral) {
                return $this->proveNeutrally($scope, $policy, $flow, $now);
            }

            if (!$this->flows->end($flow->id, [FlowStateEnum::Active], FlowStateEnum::Consumed, $now)) {
                throw new VerificationInternalException('An active flow under the scope lock could not be consumed.');
            }

            $this->scopes->writeBudget($scope->id, $scope->failureTotal, $scope->failureTotal, null);

            return new VerificationSuccessDTO(new FlowId($flow->id));
        }

        $this->flows->chargeAttempt($flow->id);

        if ($flow->flowAttempts + 1 >= $flow->maxAttempts) {
            $this->flows->end($flow->id, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Exhausted, $now);
        }

        return $this->chargeFailure($scope, $policy, $now, new InvalidVerificationCodeException('The code is not valid.'));
    }

    /**
     * The success of an immediate consumption under an eligibility-neutral policy. It ends the secret, not the flow:
     * the flow goes on counting attempts like one prepared without a code, and like that one it never accepts a code
     * again. The attempt is charged to the flow and to the scope's budget exactly as a wrong one is, without a reset,
     * so what another session sees next does not depend on the outcome.
     */
    private function proveNeutrally(ScopeRowDTO $scope, VerificationPolicy $policy, FlowRowDTO $flow, DateTimeImmutable $now): VerificationSuccessDTO
    {
        if (!$this->flows->spendCode($flow->id)) {
            throw new VerificationInternalException('An active flow under the scope lock could not be consumed.');
        }

        if ($flow->flowAttempts + 1 >= $flow->maxAttempts) {
            $this->flows->end($flow->id, [FlowStateEnum::Open], FlowStateEnum::Exhausted, $now);
        }

        $this->chargeBudget($scope, $policy, $now);

        return new VerificationSuccessDTO(new FlowId($flow->id));
    }

    /**
     * The flow a `verify` compares against, or `null` when there is none for this scope.
     *
     * With an explicit id the flow is read without a lock first: the id is chosen by the caller, and only a flow of
     * the scope already locked may be locked (lock order: scope first, then its own rows). A flow of another
     * scope is reported as `null`, exactly like an unknown id.
     */
    private function selectFlow(ScopeRowDTO $scope, ?FlowId $flowId): ?FlowRowDTO
    {
        if ($flowId !== null) {
            $flow = $this->flows->find($flowId->value);

            return $flow !== null && $flow->scopeId === $scope->id ? $this->lockUnlessReserved($flowId->value) : null;
        }

        return $this->flows->findLive($scope->id)[0] ?? null;
    }

    /**
     * What `verify` answers when there is no live flow to compare with. Only a named flow that expired or used up its
     * attempts says so; anything else, an unknown flow included, is the neutral refusal.
     */
    private function refusalForUnusable(?FlowRowDTO $flow): Throwable
    {
        return match ($flow?->state) {
            FlowStateEnum::Expired => new VerificationCodeExpiredException('The code has expired.'),
            FlowStateEnum::Exhausted => new VerificationAttemptsExhaustedException('No attempts remain.'),
            default => new InvalidVerificationCodeException('The code is not valid.'),
        };
    }

    /**
     * Pays the cost of one fingerprint and one constant-time comparison when there is no stored code to compare with,
     * so a refusal without a code costs about what a wrong code does. The comparison is against 32 zero bytes, so the
     * result is `false` for every practical purpose; it is returned so the comparison is the one the caller acts on.
     */
    private function compareAgainstNothing(
        ActorKey $actor,
        VerificationPurpose $purpose,
        VerificationPolicy $policy,
        #[SensitiveParameter]
        string $code,
    ): bool {
        $candidate = $this->fingerprinter->fingerprint(
            $actor,
            $purpose,
            0,
            $policy->codeKind,
            $this->fingerprinter->currentKeyVersion(),
            $code,
        );

        return hash_equals(str_repeat("\0", CodeFingerprinter::LENGTH), $candidate);
    }

    /**
     * Records one failed attempt on the scope's guess budget (a write under the scope lock) and returns the
     * refusal unchanged. The caller must return it from the transaction callback so it is thrown only after the
     * commit and the charge survives.
     */
    private function chargeFailure(ScopeRowDTO $scope, VerificationPolicy $policy, DateTimeImmutable $now, Throwable $refusal): Throwable
    {
        $this->chargeBudget($scope, $policy, $now);

        return $refusal;
    }

    /** Charges one attempt to the scope's guess budget; it starts the window when none is running. */
    private function chargeBudget(ScopeRowDTO $scope, VerificationPolicy $policy, DateTimeImmutable $now): void
    {
        $after = GuessBudget::afterCharge($scope, $policy, $now);
        $this->scopes->writeBudget($scope->id, $after['total'], $after['base'], $after['startedAt']);
    }

    /**
     * The decision of `releaseIssuance` under the scope lock.
     *
     * @return bool|Throwable `true` when the issuance was released; `false` when it is not the live issuance it claims
     *     to be; the refusal of an eligibility-neutral policy, returned so that the caller throws it after the commit.
     */
    private function releaseUnderLock(#[SensitiveParameter] IssuedCode $issued, ActorKey $actor, VerificationPurpose $purpose): bool|Throwable
    {
        if ($this->scopes->lockExisting($actor, $purpose) === null) {
            return false;
        }

        $policy = $this->policies->get($actor->type, $purpose);

        if ($policy->eligibilityNeutral) {
            return new ReleaseNotAllowedException('This policy does not accept releasing an issuance.');
        }

        $flow = $this->lockUnlessReserved($issued->flowId->value);
        $now = $this->clock->now();

        if ($flow === null || $flow->state !== FlowStateEnum::Active || $flow->expiresAt <= $now) {
            return false;
        }

        $stored = $this->codes->findByFlow($flow->id);

        if ($stored === null || !hash_equals($stored->fingerprint, $issued->fingerprint())) {
            return false;
        }

        // The fingerprint is not a capability: the proof is the raw code that produced it, re-derived from the
        // stored kind and key version (never the ones the caller states). A missing key is an infrastructure
        // fault, as in `verify`: nothing is released.
        $derived = $this->fingerprinter->fingerprint($actor, $purpose, $flow->id, $stored->kind, $stored->keyVersion, $issued->reveal());

        if (!hash_equals($stored->fingerprint, $derived)) {
            return false;
        }

        return $this->flows->end($flow->id, [FlowStateEnum::Active], FlowStateEnum::Released, $now);
    }

    /**
     * Best effort after a second stage of `issue` that failed before its commit; never after a failed commit, which
     * says nothing about whether the connection can be used again.
     *
     * A raw code is returned only after its transaction commits, and that same transaction moves the flow from `open`
     * to `active`. A flow still `open` therefore never had a code issued, and only such a flow is ended (the update is
     * conditional on `open`). An `open` flow that another caller prepared without a code meanwhile is not ended
     * either: it is prepared, not unissued. Failing here leaves the flow `open` until it expires, equally counted
     * (conservative).
     */
    private function releaseUnissued(FlowId $flowId): void
    {
        try {
            // Read before the transaction for the reason given in `beforeTheLock`: the row check below must see the latest commit.
            $probe = $this->flows->find($flowId->value);

            $this->transact(TransactionOwnershipEnum::Library, 'issue', function () use ($flowId, $probe): bool {
                if ($probe === null || $this->scopes->lockById($probe->scopeId) === null || $this->codes->findByFlow($flowId->value) !== null) {
                    return false;
                }

                return $this->flows->end($flowId->value, [FlowStateEnum::Open], FlowStateEnum::Released, $this->clock->now());
            });
        } catch (Throwable $exception) {
            // Best effort that must never mask the failure being handled: whatever this cleanup raises is logged by
            // class and dropped, and the caller still gets the primary error.
            $this->log('warning', 'Could not release an unissued flow; it stays open until it expires.', [
                'flow_id' => $flowId->value,
                'exception' => $exception::class,
            ]);
        }

        $this->afterFlowWrite($flowId->value, 'issue');
    }

    /**
     * Asks a replacement throttle, once and before the scope is locked. It fails closed: whatever the throttle throws
     * reaches the caller unchanged and nothing is started. A backend that cannot answer signals it with a library
     * exception (see {@see IssuanceThrottleInterface}).
     */
    private function callExternalThrottle(ActorKey $actor, VerificationPurpose $purpose): void
    {
        $this->throttle->assertAllowed($actor->type, $actor->id, $purpose);
    }

    /**
     * Refuses a call made in the wrong transaction state, before any work.
     *
     * @throws ActiveTransactionException With `Library` ownership inside an open transaction.
     * @throws NoActiveTransactionException With `Consumer` ownership without an open transaction.
     */
    private function assertOwnership(TransactionOwnershipEnum $ownership): void
    {
        if ($ownership === TransactionOwnershipEnum::Library && $this->pdo->inTransaction()) {
            throw new ActiveTransactionException('This operation must not run inside an open transaction.');
        }

        if ($ownership === TransactionOwnershipEnum::Consumer && !$this->pdo->inTransaction()) {
            throw new NoActiveTransactionException('This operation needs the consumer\'s open transaction.');
        }
    }

    /**
     * Runs the callback in a library-owned transaction, or directly inside the consumer's.
     *
     * A scope row purged between its creation and its lock re-runs a library-owned transaction a few times, and so
     * does a snapshot conflict: a consumer ends its reservation without the scope lock, so its commit can land between
     * the plain read of a flow and the lock on it. In the consumer's transaction nothing can be re-run, so both are
     * reported as a retryable infrastructure error. Any other failure is classified by {@see self::classified()}: it
     * is not blindly converted.
     */
    private function transact(TransactionOwnershipEnum $ownership, string $operation, callable $callback): mixed
    {
        $attempt = 0;

        while (true) {
            try {
                return $ownership === TransactionOwnershipEnum::Library ? $this->runner->run($callback) : $callback();
            } catch (Throwable $exception) {
                $vanished = $exception instanceof ScopeVanishedException;

                if (($vanished || TransientFailure::isSnapshotConflict($exception)) && $ownership === TransactionOwnershipEnum::Library && ++$attempt < self::MAX_RUNS) {
                    continue;
                }

                throw $vanished ? $this->retryable($operation, $exception) : $this->classified($operation, $exception);
            }
        }
    }

    /**
     * What a caller sees for a failure: a library exception and any failure the library cannot classify surface
     * unchanged (a programming error, an unclassified storage or external error, a shared dependency's own exception),
     * and only a storage failure after which nothing is left half-done becomes a retryable infrastructure error that
     * keeps the original as its cause: a deadlock, a snapshot conflict, or a lock wait timeout once no transaction is
     * open (the runner has rolled a library-owned one back; the consumer's own open transaction keeps its earlier work
     * after a timeout, so the failure stays the original and the consumer rolls back). See {@see TransientFailure}.
     */
    private function classified(string $operation, Throwable $failure): Throwable
    {
        if ($failure instanceof VerificationExceptionInterface || !TransientFailure::matches($failure, $this->pdo)) {
            return $failure;
        }

        return $this->retryable($operation, $failure);
    }

    /**
     * The retryable infrastructure error for a failure that left nothing half-done, logged by class; the original is
     * its cause.
     */
    private function retryable(string $operation, Throwable $cause): VerificationInfrastructureException
    {
        $this->log('warning', 'Verification infrastructure failure.', [
            'operation' => $operation,
            'exception' => $cause::class,
        ]);

        return new VerificationInfrastructureException('Verification infrastructure failure during ' . $operation . '.', previous: $cause);
    }

    /**
     * Writes to the host's logger without ever letting it fail the operation: a logger that throws must not replace
     * a committed result or the primary error that the logging is about.
     *
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable) {
            // Nothing is left to report to: the operation's own outcome is what the caller must see.
        }
    }
}
