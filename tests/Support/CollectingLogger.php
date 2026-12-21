<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/** A PSR-3 logger that keeps what it was given as `level: message` lines. */
final class CollectingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    /** @param array<mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = (is_string($level) ? $level : 'unknown') . ': ' . $message;
    }
}
