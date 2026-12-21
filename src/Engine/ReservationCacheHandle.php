<?php

declare(strict_types=1);

namespace Maatify\Verification\Engine;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Contract\CacheInvalidationHandle;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Value\ActorKey;
use Psr\Log\LoggerInterface;

/**
 * The handle `finalizeConsumption` returns: drops the actor's cached views when the consumer calls it after its own
 * commit. Without a cache it does nothing; a cache failure is swallowed and logged, never raised.
 *
 * @internal
 */
final readonly class ReservationCacheHandle implements CacheInvalidationHandle
{
    public function __construct(
        private ?VerificationReadCacheInterface $cache,
        private ?ActorKey $actor,
        private LoggerInterface $logger,
    ) {}

    public function invalidate(): void
    {
        if ($this->cache === null || $this->actor === null) {
            return;
        }

        try {
            $this->cache->invalidateActor($this->actor);
        } catch (VerificationInfrastructureException $exception) {
            $this->logger->warning('The read cache could not be dropped after a consumption.', [
                'exception' => $exception::class,
            ]);
        }
    }
}
