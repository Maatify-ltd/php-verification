<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use PDO;
use RuntimeException;

/**
 * G5 item (d): the consumer's connection is cut before its COMMIT reaches the server, cut after the server committed
 * but before the answer came back, and its COMMIT is held on the wire while the library acts. A fault-injecting TCP
 * proxy (`Support/fault-proxy.php`) sits on the consumer's connection only; the library's connection is direct. In every
 * case the flow's row state, not the consumer's report, decides what `releaseConsumption` may do (design 3.8a,
 * D20).
 */
final class ConsumeFaultInjectionTest extends EngineTestCase
{
    /** @var list<resource> */
    private array $processes = [];
    private string $directory = '';

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        $this->processes = [];

        if ($this->directory !== '') {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($this->directory);
        }

        parent::tearDown();
    }

    private function reservation(): ConsumeReservation
    {
        $issued = $this->issued();
        $success = $this->service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
        self::assertInstanceOf(ConsumeReservation::class, $success->reservation);

        return $success->reservation;
    }

    /** Starts the proxy in front of the database and returns the port it listens on. */
    private function proxy(string $mode): int
    {
        $dsn = (string) getenv('VERIFICATION_INTEGRATION_DB_DSN');
        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);
        $this->directory = sys_get_temp_dir() . '/verification-fault-' . bin2hex(random_bytes(6));
        mkdir($this->directory);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/fault-proxy.php', $host[1] ?? '127.0.0.1', $port[1] ?? '3306', $mode, $this->directory],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->processes[] = $process;

        $out = self::stream($pipes, 1);
        $read = [$out];
        $write = null;
        $except = null;
        self::assertGreaterThan(0, stream_select($read, $write, $except, 20), 'The proxy did not start.');
        $line = fgets($out);
        self::assertIsString($line);
        self::assertMatchesRegularExpression('/^READY \d+$/', trim($line));

        return (int) substr(trim($line), 6);
    }

    /** @return array{resource, resource} The consumer process and its stdout. */
    private function consumer(int $port, ConsumeReservation $reservation): array
    {
        $job = json_encode([
            'port' => $port,
            'flow' => $reservation->flowId->value,
            'token' => $reservation->token(),
            'until' => $reservation->consumeUntil->format('Y-m-d H:i:s.u'),
            'clock' => '2026-06-01 10:00:00',
        ], JSON_THROW_ON_ERROR);

        $pipes = [];
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/consume-child.php', $job], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->processes[] = $process;

        return [$process, self::stream($pipes, 1)];
    }

    /**
     * @param resource $stdout
     *
     * @return array<string, mixed>
     */
    private function verdict(mixed $stdout): array
    {
        $text = stream_get_contents($stdout);
        self::assertIsString($text);
        $verdict = json_decode(trim($text), true);

        if (!is_array($verdict)) {
            throw new RuntimeException('The consumer printed no verdict: ' . $text);
        }

        /** @var array<string, mixed> $verdict */
        return $verdict;
    }

    /**
     * @return resource
     */
    private static function stream(mixed $pipes, int $index): mixed
    {
        $pipe = is_array($pipes) ? ($pipes[$index] ?? null) : null;

        return is_resource($pipe) ? $pipe : throw new RuntimeException('The process has no pipe ' . $index . '.');
    }

    private function libraryConnection(): PDO
    {
        return IntegrationDatabase::connect();
    }

    public function testACommitThatNeverReachedTheServerLeavesTheFlowReservedAndTheDatabaseProvesItCanBeRestored(): void
    {
        $reservation = $this->reservation();
        [, $stdout] = $this->consumer($this->proxy('cut-before'), $reservation);

        $verdict = $this->verdict($stdout);

        self::assertTrue($verdict['finalized']);
        self::assertSame('error', $verdict['commit'], 'The consumer saw its connection fail.');
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId), 'The server rolled the finalize back.');

        self::assertTrue($this->build(pdo: $this->libraryConnection())->releaseConsumption($reservation));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($reservation->flowId));
    }

    public function testACommitTheServerExecutedButWhoseAnswerWasLostIsNeverRestored(): void
    {
        $reservation = $this->reservation();
        [, $stdout] = $this->consumer($this->proxy('cut-after'), $reservation);

        $verdict = $this->verdict($stdout);

        self::assertTrue($verdict['finalized']);
        self::assertSame('error', $verdict['commit'], 'The consumer does not know the outcome.');
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId), 'The server committed.');

        self::assertFalse($this->build(pdo: $this->libraryConnection())->releaseConsumption($reservation));
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
    }

    public function testACommitHeldOnTheWireBlocksNoOneAndTheFlowIsNeverRestoredAroundIt(): void
    {
        $reservation = $this->reservation();
        $library = $this->build(pdo: $this->libraryConnection());
        [, $stdout] = $this->consumer($this->proxy('hold'), $reservation);

        $deadline = microtime(true) + 30;
        while (!is_file($this->directory . '/held')) {
            self::assertLessThan($deadline, microtime(true), 'The consumer never reached its COMMIT.');
            usleep(10_000);
        }

        $started = microtime(true);
        self::assertFalse($library->releaseConsumption($reservation), 'The consumer holds the row: not restorable now.');
        self::assertLessThan(2.0, microtime(true) - $started, 'Without waiting.');
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));

        file_put_contents($this->directory . '/proceed', '1');
        $verdict = $this->verdict($stdout);

        self::assertSame('ok', $verdict['commit']);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
        self::assertFalse($library->releaseConsumption($reservation));
    }
}
