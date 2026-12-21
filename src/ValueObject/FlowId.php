<?php

declare(strict_types=1);

namespace Maatify\Verification\ValueObject;

use Maatify\Verification\Exception\InvalidIdentifierException;

/**
 * The independent identifier of one verification flow.
 *
 * A positive integer. Within a scope a smaller id means an older flow, which is how "oldest live flow" is
 * decided; the id is not a secret and not an ordering token for consumers.
 */
final readonly class FlowId
{
    /**
     * @param int $value A positive integer. A caller without `strict_types` gets PHP's ordinary scalar coercion
     *                   (`'007'` and `true` become 7 and 1); a library cannot narrow that for it.
     *
     * @throws InvalidIdentifierException When the value is not positive.
     */
    public function __construct(public int $value)
    {
        if ($value < 1) {
            throw new InvalidIdentifierException('Flow id must be a positive integer.');
        }
    }

    /**
     * Equality of the identifier.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
