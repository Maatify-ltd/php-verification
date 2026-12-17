<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Support;

use Maatify\Verification\Tests\Support\DisposableDatabaseGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DisposableDatabaseGuardTest extends TestCase
{
    private const DSN = 'mysql:host=127.0.0.1;port=49152;dbname=verification_integration;charset=utf8mb4';
    private const TOKEN = '0123456789abcdef';

    public function testAcceptsTheDisposableInstanceOfTheRun(): void
    {
        $this->expectNotToPerformAssertions();

        DisposableDatabaseGuard::assertDisposable(self::DSN, 'verification_it', self::TOKEN, ['information_schema', 'verification_integration', 'maatify_it_' . self::TOKEN]);
    }

    /** @return array<string, array{string, string, ?string, list<string>}> */
    public static function refusals(): array
    {
        $marker = ['verification_integration', 'maatify_it_' . self::TOKEN];

        return [
            'remote host' => ['mysql:host=db.example.com;dbname=verification_integration', 'verification_it', self::TOKEN, $marker],
            'no host' => ['mysql:dbname=verification_integration', 'verification_it', self::TOKEN, $marker],
            'host that merely starts like loopback' => ['mysql:host=127.0.0.1.evil.test;dbname=verification_integration', 'verification_it', self::TOKEN, $marker],
            'application database' => ['mysql:host=127.0.0.1;dbname=atharsphere_main_db_test', 'verification_it', self::TOKEN, $marker],
            'no database in the DSN' => ['mysql:host=127.0.0.1', 'verification_it', self::TOKEN, $marker],
            'other user' => [self::DSN, 'root', self::TOKEN, $marker],
            'missing token' => [self::DSN, 'verification_it', null, $marker],
            'malformed token' => [self::DSN, 'verification_it', 'not-a-token', $marker],
            'marker database absent (foreign instance)' => [self::DSN, 'verification_it', self::TOKEN, ['verification_integration', 'mysql']],
            'marker of another run' => [self::DSN, 'verification_it', self::TOKEN, ['verification_integration', 'maatify_it_fedcba9876543210']],
        ];
    }

    /** @param list<string> $databases */
    #[DataProvider('refusals')]
    public function testRefusesAnythingNotProvenDisposable(string $dsn, string $user, ?string $token, array $databases): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to run destructive Integration tests');

        DisposableDatabaseGuard::assertDisposable($dsn, $user, $token, $databases);
    }
}
