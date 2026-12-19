<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/** Records the `operation` of every warning, which is all the engine logs about a failed cache call. */
final class WarningLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $warnings = [];

    /** @param array<mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $operation = $context['operation'] ?? '';

        if ($level === 'warning') {
            $this->warnings[] = is_string($operation) ? $operation : '';
        }
    }
}
