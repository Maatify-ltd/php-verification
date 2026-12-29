<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Contract\CacheInvalidationHandleInterface;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\ValueObject\ActorKey;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The handle `finalizeConsumption` returns: drops the actor's cached views when the consumer calls it after its own
 * commit. Without a cache it does nothing; a cache failure of any kind is swallowed and logged, never raised: the
 * consumption it follows is final.
 *
 * @internal
 */
final readonly class ReservationCacheHandle implements CacheInvalidationHandleInterface
{
    public function __construct(
        private ?VerificationReadCacheInterface $cache,
        private ?ActorKey $actor,
        private LoggerInterface $logger,
    ) {}

    /** Drops the actor's cached views. It never throws, and calling it again is harmless. */
    public function invalidate(): void
    {
        if ($this->cache === null || $this->actor === null) {
            return;
        }

        try {
            $this->cache->invalidateActor($this->actor);
        } catch (Throwable $exception) {
            // Runs after the consumer's commit: nothing the cache or the logger does may undo or mask a consumption
            // that is final. An outage is a warning; any other failure is a defect in the cache (error level).
            try {
                $this->logger->log(
                    $exception instanceof VerificationInfrastructureException ? 'warning' : 'error',
                    'The read cache could not be dropped after a consumption.',
                    ['exception' => $exception::class],
                );
            } catch (Throwable) {
                // A logger that throws changes nothing about the consumption.
            }
        }
    }
}
