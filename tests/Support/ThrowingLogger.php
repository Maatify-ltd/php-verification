<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/** A logger whose sink is broken: every call throws. */
final class ThrowingLogger extends AbstractLogger
{
    public int $calls = 0;

    /** @param array<mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        ++$this->calls;

        throw new RuntimeException('the log sink is down');
    }
}
