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
 * The periodic purge: ends what is past its time, then deletes what no protection needs any more.
 *
 * One run, in library-owned transactions only and on one instant read once from the injected clock:
 *
 * 1. A live flow (`open` or `active`) past its expiry becomes `expired`, and a reservation (`consuming`) past its
 *    end becomes `consume_unconfirmed`, per scope under that scope's lock. A scope another transaction holds is
 *    skipped, never waited for, and left for the next run.
 * 2. Ended flows created before `now - retention` are deleted with their stored codes, by primary key, in batches
 *    that lock the ledger rows and then their code rows with `SKIP LOCKED`, without the scope lock. A `consumed`
 *    flow whose budget reset is still pending (its `budget_mark` is above the scope's `failure_base`) is kept. A
 *    live flow is never deleted, a reserved one is never touched before its end, and a row locked by a consumer
 *    is skipped.
 * 3. A scope row is deleted only when no ledger row refers to it and nothing of its guess budget can still count (no
 *    failure is recorded, or its window started before `now - retention`), both checked again under its own lock taken
 *    with `SKIP LOCKED`.
 *
 * Steps 2 and 3 pick their candidates with a plain read before the transaction, and the transaction locks before it
 * reads anything else: a commit of another session in between is met as a changed row, never as a snapshot conflict.
 * It takes a scope's locks in the order a request takes them, so the two never deadlock over it.
 *
 * The retention must cover the longest counting window of the registered policies (cooldown, guess budget and
 * issuance limits), because those counters read the ledger; a shorter one is refused and nothing is deleted. A
 * window raised later needs the retention raised first.
 *
 * The host schedules the run; the library never runs it on its own.
 */
final class PurgeExpiredCodes
{
    /**
     * Takes already-built collaborators; {@see \Maatify\Verification\Factory\VerificationFactory::purgeFromPdo()}
     * builds them on one connection.
     *
     * @param PDO $pdo The one connection the repositories and the transaction runner were built on; in
     *                 `PDO::ERRMODE_EXCEPTION`.
     * @param int $batchSize Rows locked per batch, 1 to 1000.
     * @param int $maxBatches Batches per phase in one run, at least 1; a run that reaches it leaves the rest for the next.
     *
     * @throws InvalidValueException When `$pdo` is not in `PDO::ERRMODE_EXCEPTION`, or a size is out of range.
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly VerificationPolicyRegistry $policies,
        private readonly ClockInterface $clock,
        private readonly ScopeRepository $scopes,
        private readonly FlowRepository $flows,
        private readonly PdoTransactionRunner $runner,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $batchSize = 200,
        private readonly int $maxBatches = 50,
    ) {
        Connection::requireExceptionMode($pdo);

        if ($batchSize < 1 || $batchSize > 1000 || $maxBatches < 1) {
            throw new InvalidValueException('The batch size is 1 to 1000 and at least one batch is allowed.');
        }
    }

    /**
     * The shortest retention the registered policies allow, in seconds: their longest counting window, or 0 when no
     * policy is registered.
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
     * Runs the purge once, as the class describes, and reports what it ended and deleted.
     *
     * It can be repeated at any time: what a run leaves, because it reached its batch limit or because the rows were
     * locked elsewhere, is the next run's work.
     *
     * @param int $retentionSeconds How long ended records are kept, at least {@see self::minimumRetentionSeconds()}.
     *
     * @throws RetentionTooShortException When the retention is below the minimum; nothing is changed.
     * @throws ActiveTransactionException Inside an open transaction.
     * @throws VerificationInfrastructureException When a step was rolled back (a deadlock or a snapshot conflict, or a
     *     lock wait timeout in the purge's own transaction); retryable, and what was done before stays done.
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
            $due = $this->flows->dueFlows($now, $after, $this->batchSize);

            foreach ($due as $scopeId => $flowId) {
                $counts = $this->runner->run(fn(): array => $this->endDueFlow($scopeId, $flowId, $now));
                $expired += $counts[0];
                $unconfirmed += $counts[1];
            }

            if ($due === [] || count($due) < $this->batchSize) {
                break;
            }

            $after = max(array_keys($due));
        }

        return [$expired, $unconfirmed];
    }

    /**
     * Ends one due flow under its scope's lock. The flow is locked by its id: found through an index of the ledger, the
     * lock would cover the gap where the scope before this one stores its next flow.
     *
     * @return array{int, int}
     */
    private function endDueFlow(int $scopeId, int $flowId, DateTimeImmutable $now): array
    {
        $flow = $this->scopes->lockByIdSkipLocked($scopeId) === null ? null : $this->flows->findForUpdateSkipLocked($flowId);

        if ($flow === null) {
            return [0, 0];
        }

        if ($flow->state === FlowStateEnum::Consuming) {
            return [0, $flow->consumeUntil !== null && $flow->consumeUntil <= $now && $this->flows->markUnconfirmed($flow->id, $now) ? 1 : 0];
        }

        return [$flow->expiresAt <= $now && $this->flows->end($flow->id, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Expired, $now) ? 1 : 0, 0];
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
            $candidates = $this->flows->purgeCandidates($cutoff, $after, $this->batchSize);

            if ($candidates === []) {
                break;
            }

            [$deleted, $codeCount] = $this->runner->run(fn(): array => $this->flows->deleteWithCodes($this->flows->lockFlows($candidates, endedOnly: true)));
            $flows += $deleted;
            $codes += $codeCount;

            if (count($candidates) < $this->batchSize) {
                break;
            }

            $after = max($candidates);
        }

        return [$flows, $codes];
    }

    /** @return int Scopes deleted. */
    private function deleteIdleScopes(DateTimeImmutable $cutoff): int
    {
        $deleted = 0;

        $after = 0;

        for ($batch = 0; $batch < $this->maxBatches; ++$batch) {
            $candidates = $this->scopes->purgeCandidates($cutoff, $after, $this->batchSize);

            if ($candidates === []) {
                break;
            }

            $deleted += $this->runner->run(function () use ($candidates, $cutoff): int {
                $count = 0;

                foreach ($this->scopes->lockPurgeable($candidates, $cutoff) as $scopeId) {
                    if ($this->scopes->delete($scopeId)) {
                        ++$count;
                    }
                }

                return $count;
            });

            if (count($candidates) < $this->batchSize) {
                break;
            }

            $after = max(array_keys($candidates));
        }

        return $deleted;
    }
}
