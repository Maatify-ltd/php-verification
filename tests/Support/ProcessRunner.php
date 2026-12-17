<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use RuntimeException;

/** Runs a command without a shell and returns its exit status and output streams. */
final class ProcessRunner
{
    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     * @return array{status: int, stdout: string, stderr: string}
     */
    public static function run(array $command, ?string $workingDirectory, array $environment): array
    {
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory, $environment);
        $stdoutPipe = self::pipe($pipes, 1);
        $stderrPipe = self::pipe($pipes, 2);
        if (!is_resource($process) || !is_resource($stdoutPipe) || !is_resource($stderrPipe)) {
            throw new RuntimeException('Cannot start ' . implode(' ', $command));
        }

        $stdout = stream_get_contents($stdoutPipe);
        $stderr = stream_get_contents($stderrPipe);

        return [
            'status' => proc_close($process),
            'stdout' => $stdout === false ? '' : $stdout,
            'stderr' => $stderr === false ? '' : $stderr,
        ];
    }

    /** @return resource|null */
    private static function pipe(mixed $pipes, int $index): mixed
    {
        $pipe = is_array($pipes) ? ($pipes[$index] ?? null) : null;

        return is_resource($pipe) ? $pipe : null;
    }
}
