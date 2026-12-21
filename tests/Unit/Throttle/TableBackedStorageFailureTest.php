<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Throttle;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Repository\Pdo\Timestamp;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Adapter\Pdo\TableBackedIssuanceThrottle;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * The throttle contract: a backend that cannot answer fails closed. The built-in throttle classifies a read the server
 * rolled back (a deadlock, a lock wait timeout) as a retryable infrastructure failure when a consumer calls it
 * directly, and lets every other storage failure through unchanged. Inside the engine's own transaction it lets
 * the original `PDOException` through always, because the transaction runner replays a deadlock by recognising that
 * exact exception, and the engine classifies the failure itself.
 */
final class TableBackedStorageFailureTest extends TestCase
{
    private static function throttle(PDOException $failure): TableBackedIssuanceThrottle
    {
        $pdo = self::createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn(PDO::ERRMODE_EXCEPTION);
        $pdo->method('prepare')->willThrowException($failure);

        return new TableBackedIssuanceThrottle(
            $pdo,
            MutableClock::at('2026-01-01 00:00:00'),
            new VerificationPolicyRegistry([Policies::email()]),
            new FlowRepository($pdo),
        );
    }

    private static function direct(PDOException $failure): void
    {
        self::throttle($failure)->assertAllowed(new ActorType('customer'), 'user-1', new VerificationPurpose('email_verification'));
    }

    /** A rolled-back read (lock wait timeout, deadlock) is the classified condition: retryable, cause kept. */
    public function testADirectCallReportsAServerRollbackAsARetryableInfrastructureFailure(): void
    {
        foreach ([1205, 1213, '1213'] as $driverCode) {
            $failure = new PDOException('rolled back by the server');
            $failure->errorInfo = ['HY000', $driverCode, 'rolled back by the server'];

            try {
                self::direct($failure);
                self::fail('The failure must reach the caller.');
            } catch (VerificationInfrastructureException $caught) {
                self::assertSame($failure, $caught->getPrevious());
                self::assertTrue($caught->isRetryable());
            }
        }
    }

    /** Anything else is not classified, so it is neither hidden nor called retryable: it propagates unchanged. */
    public function testADirectCallLetsAnUnclassifiedStorageFailureThroughUnchanged(): void
    {
        $unclassified = [
            new PDOException('server has gone away'),
            self::withInfo(new PDOException('no such table'), ['42S02', 1146, 'no such table']),
            self::withInfo(new PDOException('duplicate'), ['23000', 1062, 'duplicate']),
        ];

        foreach ($unclassified as $failure) {
            try {
                self::direct($failure);
                self::fail('The failure must reach the caller.');
            } catch (PDOException $caught) {
                self::assertSame($failure, $caught);
            }
        }
    }

    /**
     * @param array<int, mixed> $info
     */
    private static function withInfo(PDOException $failure, array $info): PDOException
    {
        $failure->errorInfo = $info;

        return $failure;
    }

    public function testTheEngineEntryPointKeepsTheOriginalExceptionSoADeadlockStaysReplayable(): void
    {
        $failure = new PDOException('Deadlock found when trying to get lock');
        $throttle = self::throttle($failure);

        try {
            $throttle->assertAllowedAt(new ActorType('customer'), 'user-1', new VerificationPurpose('email_verification'), MutableClock::at('2026-01-01 00:00:00')->now());
            self::fail('The storage failure should have propagated.');
        } catch (PDOException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function testALimitRefusalIsNotMistakenForAStorageFailure(): void
    {
        $clock = MutableClock::at('2026-01-01 00:00:00');
        $statement = self::createStub(PDOStatement::class);
        $statement->method('fetchAll')->willReturn([['created_at' => Timestamp::toStorage($clock->now())]]);
        $pdo = self::createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn(PDO::ERRMODE_EXCEPTION);
        $pdo->method('prepare')->willReturn($statement);
        $throttle = new TableBackedIssuanceThrottle($pdo, $clock, new VerificationPolicyRegistry([Policies::email(limits: [3600 => 1])]), new FlowRepository($pdo));

        $this->expectException(VerificationRateLimitedException::class);

        $throttle->assertAllowed(new ActorType('customer'), 'user-1', new VerificationPurpose('email_verification'));
    }
}
