<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\RetentionTooShortException;
use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Repository\Pdo\Connection;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use Maatify\Verification\Repository\Pdo\ScopeRepository;
use Maatify\Verification\Repository\Pdo\Timestamp;
use Maatify\Verification\Repository\Pdo\TransientFailure;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\PurgeReportDTO;
use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The periodic purge (design 3.3): ends what is past its time, then deletes what no protection needs any more.
 *
 * One run, in library-owned transactions only and on one instant read once from the injected clock:
 *
 * 1. A live flow (`open` or `active`) past its expiry becomes `expired`, and a reservation (`consuming`) past its
 *    end becomes `consume_unconfirmed`, per scope under that scope's lock. A scope another transaction holds is
 *    skipped, never waited for, and left for the next run.
 * 2. Ended flows created before `now - retention` are deleted with their stored codes, by primary key, in batches
 *    that lock rows with `SKIP LOCKED`. A `consumed` flow whose budget reset is still pending (its `budget_mark`
 *    is above the scope's `failure_base`) is kept. A live flow is never deleted, a reserved one is never touched
 *    before its end, and a row locked by a consumer is skipped.
 * 3. A scope row is deleted only when no ledger row refers to it and its guess-budget window is over.
 *
 * The retention must cover the longest counting window of the registered policies (cooldown, guess budget and
 * issuance limits), because those counters read the ledger; a shorter one is refused and nothing is deleted. A
 * window raised later needs the retention raised first (design 3.3).
 *
 * The host schedules the run; the library never runs it on its own.
 */
final class PurgeExpiredCodes
{
    private readonly ScopeRepository $scopes;
    private readonly FlowRepository $flows;
    private readonly PdoTransactionRunner $runner;
    private readonly LoggerInterface $logger;

    /**
     * @param PDO $pdo The connection of the library; in `PDO::ERRMODE_EXCEPTION`.
     * @param int $batchSize Rows locked per batch, 1 to 1000.
     * @param int $maxBatches Batches per phase in one run, at least 1; a run that reaches it leaves the rest for the next.
     * @param int $maxDeadlockRetries Deadlock replays of a transaction, 0 to 3.
     *
     * @throws InvalidValueException When `$pdo` is not in `PDO::ERRMODE_EXCEPTION`, or a size is out of range.
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly VerificationPolicyRegistry $policies,
        private readonly ClockInterface $clock,
        ?LoggerInterface $logger = null,
        private readonly int $batchSize = 200,
        private readonly int $maxBatches = 50,
        int $maxDeadlockRetries = 2,
    ) {
        Connection::requireExceptionMode($pdo);

        if ($batchSize < 1 || $batchSize > 1000 || $maxBatches < 1) {
            throw new InvalidValueException('The batch size is 1 to 1000 and at least one batch is allowed.');
        }

        $this->scopes = new ScopeRepository($pdo);
        $this->flows = new FlowRepository($pdo);
        $this->runner = new PdoTransactionRunner($pdo, $maxDeadlockRetries);
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * The shortest retention the registered policies allow, in seconds: their longest counting window.
     */
    public function minimumRetentionSeconds(): int
    {
        $longest = 0;

        foreach ($this->policies->all() as $policy) {
            $longest = max($longest, $policy->resendCooldownWindowSeconds, $policy->failureBudgetWindowSeconds, ...array_keys($policy->issuanceLimits));
        }

        return $longest;
    }

    /**
     * @param int $retentionSeconds How long ended records are kept, at least {@see self::minimumRetentionSeconds()}.
     *
     * @throws RetentionTooShortException When the retention is below the minimum; nothing is changed.
     * @throws ActiveTransactionException Inside an open transaction.
     * @throws VerificationInfrastructureException When a step was rolled back (a deadlock, or a lock wait timeout in the purge's own transaction); retryable, and what was done before stays done.
     * @throws \PDOException Any other storage failure, unchanged; what was done before stays done.
     */
    public function run(int $retentionSeconds): PurgeReportDTO
    {
        if ($this->pdo->inTransaction()) {
            throw new ActiveTransactionException('The purge must not run inside an open transaction.');
        }

        $minimum = $this->minimumRetentionSeconds();

        if ($retentionSeconds < $minimum) {
            throw new RetentionTooShortException('The retention of ' . $retentionSeconds . ' seconds is below the ' . $minimum . ' seconds the registered policies count over.');
        }

        try {
            $now = $this->clock->now();
            $cutoff = Timestamp::before($now, $retentionSeconds);

            [$expired, $unconfirmed] = $this->endDueFlows($now);
            [$flows, $codes] = $this->deleteEndedFlows($cutoff);
            $scopes = $this->deleteIdleScopes($cutoff);
        } catch (Throwable $exception) {
            if ($exception instanceof VerificationExceptionInterface || !TransientFailure::matches($exception, $this->pdo)) {
                throw $exception;
            }

            try {
                $this->logger->warning('Verification purge failure.', ['exception' => $exception::class]);
            } catch (Throwable) {
                // A logger that throws must not replace the classified failure being raised below.
            }

            throw new VerificationInfrastructureException('Verification infrastructure failure during purge.', previous: $exception);
        }

        return new PurgeReportDTO($expired, $unconfirmed, $flows, $codes, $scopes);
    }

    /**
     * @return array{int, int} Flows expired and reservations left unconfirmed.
     */
    private function endDueFlows(DateTimeImmutable $now): array
    {
        $expired = 0;
        $unconfirmed = 0;

        $after = 0;

        // Pages forward by scope id: a scope that was skipped (locked elsewhere) is passed, never revisited in
        // this run, so it cannot hide the due scopes behind it. A scope has at most one live flow, so one visit
        // is enough.
        for ($batch = 0; $batch < $this->maxBatches; ++$batch) {
            $scopeIds = $this->flows->scopesWithDueFlows($now, $after, $this->batchSize);

            foreach ($scopeIds as $scopeId) {
                $counts = $this->runner->run(fn(): array => $this->endDueFlowsOf($scopeId, $now));
                $expired += $counts[0];
                $unconfirmed += $counts[1];
            }

            if ($scopeIds === [] || count($scopeIds) < $this->batchSize) {
                break;
            }

            $after = max($scopeIds);
        }

        return [$expired, $unconfirmed];
    }

    /**
     * @return array{int, int}
     */
    private function endDueFlowsOf(int $scopeId, DateTimeImmutable $now): array
    {
        if ($this->scopes->lockByIdSkipLocked($scopeId) === null) {
            return [0, 0];
        }

        $expired = 0;
        $unconfirmed = 0;

        foreach ($this->flows->lockLiveSkipLocked($scopeId) as $flow) {
            if ($flow->state === FlowStateEnum::Consuming) {
                if ($flow->consumeUntil !== null && $flow->consumeUntil <= $now && $this->flows->markUnconfirmed($flow->id, $now)) {
                    ++$unconfirmed;
                }

                continue;
            }

            if ($flow->expiresAt <= $now && $this->flows->end($flow->id, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Expired, $now)) {
                ++$expired;
            }
        }

        return [$expired, $unconfirmed];
    }

    /**
     * @return array{int, int} Flows and codes deleted.
     */
    private function deleteEndedFlows(DateTimeImmutable $cutoff): array
    {
        $flows = 0;
        $codes = 0;

        $after = 0;

        // Pages forward by flow id: candidates deferred because their code row is held elsewhere are passed, so
        // they cannot hide the deletable ones behind them; the walk ends when no candidate is left.
        for ($batch = 0; $batch < $this->maxBatches; ++$batch) {
            $result = $this->runner->run(function () use ($cutoff, $after): array {
                $ids = $this->flows->lockPurgeable($cutoff, $after, $this->batchSize);
                [$deleted, $codeCount] = $this->flows->deleteWithCodes($ids);

                return [$deleted, $codeCount, $ids === [] ? 0 : max($ids), count($ids)];
            });

            $flows += $result[0];
            $codes += $result[1];

            if ($result[3] < $this->batchSize) {
                break;
            }

            $after = $result[2];
        }

        return [$flows, $codes];
    }

    private function deleteIdleScopes(DateTimeImmutable $cutoff): int
    {
        $deleted = 0;

        for ($batch = 0; $batch < $this->maxBatches; ++$batch) {
            $result = $this->runner->run(function () use ($cutoff): int {
                $count = 0;

                foreach ($this->scopes->lockPurgeable($cutoff, $this->batchSize) as $scopeId) {
                    if ($this->scopes->delete($scopeId)) {
                        ++$count;
                    }
                }

                return $count;
            });
            $count = $result;

            if ($count === 0) {
                break;
            }

            $deleted += $count;
        }

        return $deleted;
    }
}
