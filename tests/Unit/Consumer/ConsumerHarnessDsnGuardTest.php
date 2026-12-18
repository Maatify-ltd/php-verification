<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Consumer;

use Maatify\Verification\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The consumer harness carries its own self-contained destructive-run guard.
 * It must refuse ambiguous DSNs before any connection is attempted, exactly
 * like DisposableDatabaseGuard (which it cannot import by design).
 */
final class ConsumerHarnessDsnGuardTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function ambiguousDsns(): array
    {
        return [
            'duplicate host' => ['mysql:host=127.0.0.1;port=1;dbname=verification_integration;host=db.example.com;charset=utf8mb4'],
            'duplicate dbname' => ['mysql:host=127.0.0.1;port=1;dbname=verification_integration;dbname=other;charset=utf8mb4'],
            'unix_socket' => ['mysql:host=127.0.0.1;port=1;dbname=verification_integration;charset=utf8mb4;unix_socket=/tmp/x.sock'],
            'extra parameter' => ['mysql:host=127.0.0.1;port=1;dbname=verification_integration;charset=utf8mb4;options=x'],
            'reordered' => ['mysql:dbname=verification_integration;host=127.0.0.1;port=1;charset=utf8mb4'],
            'remote host' => ['mysql:host=db.example.com;port=1;dbname=verification_integration;charset=utf8mb4'],
            'missing port' => ['mysql:host=127.0.0.1;dbname=verification_integration;charset=utf8mb4'],
        ];
    }

    #[DataProvider('ambiguousDsns')]
    public function testRefusesAnAmbiguousDsnBeforeConnecting(string $dsn): void
    {
        $result = $this->runConsumer($dsn);

        self::assertSame(2, $result['status'], $result['stderr']);
        self::assertStringContainsString('Refusing to run the consumer harness', $result['stderr']);
        self::assertStringContainsString('canonical loopback shape', $result['stderr']);
    }

    public function testACanonicalDsnPassesTheShapeCheckAndReachesTheConnectionAttempt(): void
    {
        // Port 1 is closed: the guard is satisfied, then the connection attempt fails (not exit 2).
        $result = $this->runConsumer('mysql:host=127.0.0.1;port=1;dbname=verification_integration;charset=utf8mb4');

        self::assertNotSame(2, $result['status']);
        self::assertStringNotContainsString('canonical loopback shape', $result['stderr']);
    }

    /** @return array{status: int, stdout: string, stderr: string} */
    private function runConsumer(string $dsn): array
    {
        return ProcessRunner::run(
            [PHP_BINARY, dirname(__DIR__, 3) . '/tests/Consumer/consumer.php'],
            null,
            [
                'PATH' => (string) getenv('PATH'),
                'VERIFICATION_INTEGRATION_DB_DSN' => $dsn,
                'VERIFICATION_INTEGRATION_DB_USER' => 'verification_it',
                'VERIFICATION_INTEGRATION_RUN_TOKEN' => '0123456789abcdef',
                'VERIFICATION_INTEGRATION_DB_PASSWORD' => 'x',
            ],
        );
    }
}
