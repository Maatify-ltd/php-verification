<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * Who owns the database transaction an operation runs in.
 */
enum TransactionOwnershipEnum: string
{
    /** The library opens, commits and rolls back its own transaction and refuses to run inside an open one. */
    case Library = 'library';

    /**
     * The library joins the consumer's already open transaction and never begins, commits or replays. It refuses
     * to run without an open transaction.
     */
    case Consumer = 'consumer';
}
