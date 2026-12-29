<?php

declare(strict_types=1);

namespace Maatify\Verification\ValueObject;

use Maatify\Verification\Exception\InvalidIdentifierException;

/**
 * The composite identity of an actor: its type and its id together.
 *
 * The id matches `[A-Za-z0-9._:-]{1,64}`. Comparison is byte-exact and case-sensitive, so `"5"` and `"005"` are
 * different actors and so are `"ABC"` and `"abc"`; the consumer owns the canonical spelling (for numbers,
 * `(string) $int`). There is no tenant dimension: a consumer with per-tenant ids encodes the tenant in the id.
 */
final readonly class ActorKey
{
    /** Longest actor id, in bytes. */
    public const MAX_ID_LENGTH = 64;

    private const ID_PATTERN = '/\A[A-Za-z0-9._:-]+\z/';

    /**
     * @param ActorType $type The actor type.
     * @param string $id The actor id, exactly as the consumer spells it.
     *
     * @throws InvalidIdentifierException When the id is empty, too long or outside the documented pattern.
     */
    public function __construct(
        public ActorType $type,
        public string $id,
    ) {
        if (strlen($id) > self::MAX_ID_LENGTH || preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidIdentifierException(
                'Actor id must match [A-Za-z0-9._:-]{1,' . self::MAX_ID_LENGTH . '}.',
            );
        }
    }

    /**
     * Byte-exact equality of type and id.
     */
    public function equals(self $other): bool
    {
        return $this->type->equals($other->type) && $this->id === $other->id;
    }

    /**
     * Length-prefixed canonical form `v1:<len(type)>:<type>:<len(id)>:<id>`.
     *
     * It is the single unambiguous encoding used wherever the actor becomes a key (the keys and generations of the
     * read cache, the keys of the Redis throttle), so two different actors can never produce the same string:
     * `(type_a, 12)` differs from `(type_b, 12)` and from `(type_a, 123)`.
     */
    public function canonical(): string
    {
        return sprintf(
            'v1:%d:%s:%d:%s',
            strlen($this->type->value),
            $this->type->value,
            strlen($this->id),
            $this->id,
        );
    }
}
