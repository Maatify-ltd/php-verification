<?php

declare(strict_types=1);

namespace Maatify\Verification\ValueObject;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\ValueObject\ActorKey;

/**
 * Proof of the cache generation observed before a database read began.
 *
 * A cache entry written with a token is accepted only while the actor's generation is still the one observed, so
 * a read that started before an invalidation or an erasure can never refill the cache afterwards.
 */
final readonly class ReadToken
{
    /**
     * @param ActorKey $actor The actor the read is about.
     * @param string $generation Opaque generation value chosen by the cache implementation; never empty.
     *
     * @throws InvalidValueException When the generation is empty.
     */
    public function __construct(
        public ActorKey $actor,
        public string $generation,
    ) {
        if ($generation === '') {
            throw new InvalidValueException('A read token needs a non-empty generation.');
        }
    }
}
