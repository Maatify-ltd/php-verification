<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Repository\Pdo\Tables;
use RuntimeException;

/**
 * Shared harness of the concurrency tests: each racing operation runs in its own PHP process on its own database
 * connection (`Support/engine-child.php`), and all are released together by a ready/go handshake once every one
 * is connected, never by a guessed delay.
 */
abstract class RaceTestCase extends EngineTestCase
{
    protected const string CLOCK = '2026-06-01 10:00:00';

    /**
     * @param list<array<string, mixed>> $jobs
     *
     * @return list<array<string, int|string>> One verdict per job, in job order.
     */
    protected function race(array $jobs): array
    {
        $gate = $this->openGate();
        $running = [];

        try {
            foreach ($jobs as $job) {
                $job['gate'] = $gate;
                $job['clock'] ??= self::CLOCK;
                $running[] = $this->spawn($job);
            }

            $this->release($gate, count($jobs));

            return array_map($this->finish(...), $running);
        } finally {
            $this->closeGate($gate);
        }
    }

    protected function openGate(): string
    {
        $gate = sys_get_temp_dir() . '/verification-race-' . bin2hex(random_bytes(8));
        mkdir($gate);

        return $gate;
    }

    /** Waits (bounded) until `$count` children are connected and ready, then lets them all go. */
    protected function release(string $gate, int $count): void
    {
        $deadline = microtime(true) + 30;

        while (count(glob($gate . '/ready-*') ?: []) < $count) {
            self::assertLessThan($deadline, microtime(true), 'Not every racing process connected in time.');
            usleep(1_000);
        }

        touch($gate . '/go');
    }

    protected function closeGate(string $gate): void
    {
        array_map(unlink(...), glob($gate . '/*') ?: []);
        rmdir($gate);
    }

    /**
     * @param array<string, mixed> $job
     * @param string $script The child script, in `Support/`.
     *
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    protected function spawn(array $job, string $script = 'engine-child.php'): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/' . $script, json_encode($job, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        $stdout = self::pipe($pipes, 1);
        $stderr = self::pipe($pipes, 2);

        if (!is_resource($process) || !is_resource($stdout) || !is_resource($stderr)) {
            throw new RuntimeException('Cannot start a racing process.');
        }

        return ['process' => $process, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    protected static function pipe(mixed $pipes, int $index): mixed
    {
        return is_array($pipes) ? ($pipes[$index] ?? null) : null;
    }

    /**
     * @param array{process: resource, stdout: resource, stderr: resource} $running
     *
     * @return array<string, int|string>
     */
    protected function finish(array $running): array
    {
        $out = (string) stream_get_contents($running['stdout']);
        $err = (string) stream_get_contents($running['stderr']);
        $status = proc_close($running['process']);

        self::assertSame(0, $status, 'A racing process failed: ' . $err . $out);

        $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $verdict = [];

        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            self::assertTrue(is_string($value) || is_int($value), 'Verdict field ' . $key . ' is neither text nor a number.');
            $verdict[$key] = $value;
        }

        return $verdict;
    }

    /**
     * @param list<array<string, int|string>> $verdicts
     *
     * @return array<string, int> How many verdicts carry each result (or error class).
     */
    protected function tally(array $verdicts): array
    {
        $tally = [];

        foreach ($verdicts as $verdict) {
            $key = $verdict['result'] === 'error' ? (string) $verdict['class'] : (string) $verdict['result'];
            $tally[$key] = ($tally[$key] ?? 0) + 1;
        }

        ksort($tally);

        return $tally;
    }

    protected function liveFlows(): int
    {
        return count($this->rows('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `active_slot` IS NOT NULL'));
    }
}
