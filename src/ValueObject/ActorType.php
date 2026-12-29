<?php

declare(strict_types=1);

namespace Maatify\Verification\ValueObject;

use Maatify\Verification\Exception\InvalidIdentifierException;

/**
 * The open kind of an actor (for example `customer` or `operator`).
 *
 * The library knows no actor kinds of its own. A value matches `[a-z][a-z0-9_]*` and is at most 32 bytes long.
 * Comparison is byte-exact and case-sensitive: an upper-case letter is rejected, never lowered.
 */
final readonly class ActorType
{
    /** Longest actor type, in bytes. */
    public const MAX_LENGTH = 32;

    private const PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    /**
     * @param string $value The actor type, exactly as the consumer spells it.
     *
     * @throws InvalidIdentifierException When the value is empty, too long or outside the documented pattern.
     */
    public function __construct(public string $value)
    {
        if (strlen($value) > self::MAX_LENGTH || preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidIdentifierException(
                'Actor type must match [a-z][a-z0-9_]* and be at most ' . self::MAX_LENGTH . ' bytes.',
            );
        }
    }

    /**
     * Byte-exact equality.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
