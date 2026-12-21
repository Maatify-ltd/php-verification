<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * Consistency requested by `inspect`.
 */
enum ReadConsistencyEnum: string
{
    /** Read from the database. This is the default. */
    case Fresh = 'fresh';

    /**
     * Display-only read that may come from the optional read cache and may lag the truth by the cache TTL.
     * It must never feed a protection key or a decision.
     */
    case Cached = 'cached';
}
