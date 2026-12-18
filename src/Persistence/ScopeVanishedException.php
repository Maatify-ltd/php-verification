<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use RuntimeException;

/**
 * A scope row that was just created or found was gone when locking it: a purge deleted it in between.
 *
 * The engine re-runs the whole operation in a library-owned transaction; it never reaches a consumer.
 *
 * @internal
 */
final class ScopeVanishedException extends RuntimeException {}
