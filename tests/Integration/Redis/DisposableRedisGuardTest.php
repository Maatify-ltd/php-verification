<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Redis;

use Maatify\Verification\Tests\Support\Raised;
use Maatify\Verification\Tests\Support\Redis\Endpoint;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use PHPUnit\Framework\TestCase;

/**
 * The Redis tests flush, reconfigure and restore, so they must run only against the instance the orchestration
 * started. A loopback address proves nothing (a developer's own Redis is on loopback too): the server must carry
 * this run's token under the marker key. Witnessed against a stand-in unrelated loopback server that records what it
 * is sent: the guard refuses it, and the only command it ever received is the read of the marker.
 */
final class DisposableRedisGuardTest extends TestCase
{
    /** @var resource|null */
    private $process;
    private string $log = '';

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        if ($this->log !== '' && is_file($this->log)) {
            unlink($this->log);
        }
    }

    /** The child's stdout pipe (the process API's by-reference array is typed differently by version). */
    private static function stdout(mixed $pipes): mixed
    {
        return is_array($pipes) ? ($pipes[1] ?? null) : null;
    }

    /** @return int The stand-in's port. */
    private function standIn(): int
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'fakeredis');
        $pipes = [];
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/fake-redis.php', $this->log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->process = $process;
        $out = self::stdout($pipes);
        self::assertIsResource($out);
        $port = (int) trim((string) fgets($out));
        self::assertGreaterThan(0, $port, 'The stand-in did not start.');

        return $port;
    }

    public function testAnUnrelatedLoopbackRedisIsRefusedAndNothingDestructiveIsSentToIt(): void
    {
        $port = $this->standIn();
        $token = (string) getenv('VERIFICATION_INTEGRATION_RUN_TOKEN');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $token, 'The orchestration provides the run token.');

        $refused = Raised::by(static fn() => RespClient::connectProven('127.0.0.1', $port, $token));

        self::assertInstanceOf(\RuntimeException::class, $refused);
        self::assertStringContainsString('marker', $refused->getMessage());
        self::assertSame(['GET'], array_values(array_filter(explode("\n", (string) file_get_contents($this->log)))), 'Only the proof was sent to the unproven server.');
    }

    public function testTheSameServerWithAWrongTokenAndAMalformedTokenAreRefused(): void
    {
        self::assertInstanceOf(\RuntimeException::class, Raised::by(static fn() => RespClient::connectProven(Endpoint::host(), Endpoint::port(), str_repeat('0', 16))), 'The disposable server with another run\'s token is refused.');
        self::assertInstanceOf(\RuntimeException::class, Raised::by(static fn() => RespClient::connectProven(Endpoint::host(), Endpoint::port(), '')), 'No token, no connection.');
        self::assertInstanceOf(\RuntimeException::class, Raised::by(static fn() => RespClient::connectProven('192.0.2.1', 6379, str_repeat('a', 16))), 'A non-loopback host is refused before any connection.');
    }

    public function testTheDisposableInstanceIsAccepted(): void
    {
        self::assertSame('PONG', Endpoint::resp()->command('PING'));
    }
}
