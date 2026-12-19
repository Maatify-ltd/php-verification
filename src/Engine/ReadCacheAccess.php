<?php

declare(strict_types=1);

namespace Maatify\Verification\Engine;

use DateTimeImmutable;
use Maatify\Verification\Contract\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Result\FlowView;
use Maatify\Verification\Result\LiveFlow;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\VerificationPurpose;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The engine's only door to the optional read cache, used by `inspect(..., ReadConsistency::Cached)` and by nothing
 * that decides (design D17). Every failure of the cache is swallowed and logged: the caller then reads the
 * database, so a missing, slow or broken cache never changes an outcome.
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

    /** The cached view for `$now`, or `null` on a miss or any failure. */
    public function lookup(ActorKey $actor, VerificationPurpose $purpose, DateTimeImmutable $now): ?FlowView
    {
        try {
            $view = $this->cache->get($actor, $purpose);
        } catch (Throwable $exception) {
            $this->failed('get', $exception);

            return null;
        }

        if ($view === null) {
            return null;
        }

        $flows = array_values(array_filter(
            $view->liveFlows,
            static fn(LiveFlow $flow): bool => $flow->expiresAt > $now,
        ));
        $next = $view->nextStartAllowedAt;

        return new FlowView($flows, $view->exhausted, $next !== null && $next > $now ? $next : null);
    }

    /** The generation observed before the database read, or `null` when the cache failed (nothing is stored then). */
    public function begin(ActorKey $actor): ?ReadToken
    {
        try {
            return $this->cache->beginRead($actor);
        } catch (Throwable $exception) {
            $this->failed('beginRead', $exception);

            return null;
        }
    }

    /** Stores the view read from the database, only while the generation is still the token's. */
    public function store(?ReadToken $token, VerificationPurpose $purpose, FlowView $view): void
    {
        if ($token === null) {
            return;
        }

        try {
            $this->cache->put($token, $purpose, $view, $this->ttlSeconds);
        } catch (Throwable $exception) {
            $this->failed('put', $exception);
        }
    }

    private function failed(string $operation, Throwable $exception): void
    {
        $this->logger->warning('The read cache failed; the database is read instead.', [
            'operation' => $operation,
            'exception' => $exception::class,
        ]);
    }
}
