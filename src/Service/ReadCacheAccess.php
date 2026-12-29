<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use DateTimeImmutable;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The engine's only door to the optional read cache, used by `inspect(..., ReadConsistencyEnum::Cached)` and by nothing
 * that decides. A cache that cannot answer signals it with a `VerificationInfrastructureException`; that
 * failure is swallowed and logged and the caller then reads the database, so a missing, slow or broken cache never
 * changes an outcome. Any other throwable (a programming error in the cache, an unclassified failure) is not hidden: it
 * reaches the caller.
 *
 * A hit is re-read against the clock of the moment: a flow that has expired is dropped and a start time that has
 * passed is cleared, so time-driven changes never wait for the cache lifetime. What the clock cannot recompute
 * (the guess budget flag, the attempts left) may lag by the lifetime, which is the ceiling the consumer chose.
 *
 * @internal
 */
final readonly class ReadCacheAccess
{
    public function __construct(
        private VerificationReadCacheInterface $cache,
        private LoggerInterface $logger,
        private int $ttlSeconds,
    ) {}

    /** The cached view for `$now`, or `null` on a miss or when the cache cannot answer. */
    public function lookup(ActorKey $actor, VerificationPurpose $purpose, DateTimeImmutable $now): ?FlowViewDTO
    {
        try {
            $view = $this->cache->get($actor, $purpose);
        } catch (VerificationInfrastructureException $exception) {
            $this->failed('get', $exception);

            return null;
        }

        if ($view === null) {
            return null;
        }

        $flows = array_values(array_filter(
            $view->liveFlows,
            static fn(LiveFlowDTO $flow): bool => $flow->expiresAt > $now,
        ));
        $next = $view->nextStartAllowedAt;

        return new FlowViewDTO($flows, $view->exhausted, $next !== null && $next > $now ? $next : null);
    }

    /** The generation observed before the database read, or `null` when the cache cannot answer (nothing is stored then). */
    public function begin(ActorKey $actor): ?ReadToken
    {
        try {
            return $this->cache->beginRead($actor);
        } catch (VerificationInfrastructureException $exception) {
            $this->failed('beginRead', $exception);

            return null;
        }
    }

    /** Stores the view read from the database, only while the generation is still the token's. */
    public function store(?ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view): void
    {
        if ($token === null) {
            return;
        }

        try {
            $this->cache->put($token, $purpose, $view, $this->ttlSeconds);
        } catch (VerificationInfrastructureException $exception) {
            $this->failed('put', $exception);
        }
    }

    /** Logs a failure of the cache by class; a logger that throws is ignored, so the read goes on. */
    private function failed(string $operation, VerificationInfrastructureException $exception): void
    {
        try {
            $this->logger->warning('The read cache failed; the database is read instead.', [
                'operation' => $operation,
                'exception' => $exception::class,
            ]);
        } catch (Throwable) {
            // A logger that throws must not fail the read: the database answers instead.
        }
    }
}
