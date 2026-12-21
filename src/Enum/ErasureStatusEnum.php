<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * Outcome of erasing one component of an actor's verification data.
 */
enum ErasureStatusEnum: string
{
    /** The component's data for the actor was removed. */
    case Erased = 'erased';

    /** The component is not in use (for example no read cache is configured). */
    case NotApplicable = 'not_applicable';

    /** The component holds data for the actor but cannot erase it (a throttle without the erasable capability). */
    case NotErasable = 'not_erasable';

    /** Erasure was attempted and failed; the data may remain and the operation can be retried. */
    case Failed = 'failed';

    /**
     * Whether this status allows claiming the component is clear of the actor's data.
     */
    public function isClear(): bool
    {
        return $this === self::Erased || $this === self::NotApplicable;
    }
}
