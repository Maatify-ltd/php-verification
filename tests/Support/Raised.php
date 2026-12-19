<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Closure;
use Throwable;

/**
 * The exception a call raises, or `null`. A test asserts on the result instead of putting an assertion inside a
 * `try`, where a broad `catch` would swallow the assertion's own failure and turn a broken guarantee into a pass.
 */
final class Raised
{
    private function __construct() {}

    /** @param Closure(): mixed $call */
    public static function by(Closure $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }
}
