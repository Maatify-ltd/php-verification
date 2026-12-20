<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Throttle;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Persistence\Timestamp;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Throttle\TableBackedIssuanceThrottle;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * The throttle contract: a backend that cannot answer fails closed with an exception of this library. The
 * built-in throttle honours that when a consumer calls it directly. Inside the engine's own transaction it lets
 * the original `PDOException` through instead, because the transaction runner replays a deadlock by recognising
 * that exact exception, and the engine converts whatever is left to an infrastructure failure itself.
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
        );
    }

    public function testADirectCallReportsAStorageFailureAsAnInfrastructureFailure(): void
    {
        $failure = new PDOException('server has gone away');
        $this->expectException(VerificationInfrastructureException::class);

        try {
            self::throttle($failure)->assertAllowed(new ActorType('customer'), 'user-1', new VerificationPurpose('email_verification'));
        } catch (VerificationInfrastructureException $caught) {
            self::assertSame($failure, $caught->getPrevious());

            throw $caught;
        }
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
        $throttle = new TableBackedIssuanceThrottle($pdo, $clock, new VerificationPolicyRegistry([Policies::email(limits: [3600 => 1])]));

        $this->expectException(VerificationRateLimitedException::class);

        $throttle->assertAllowed(new ActorType('customer'), 'user-1', new VerificationPurpose('email_verification'));
    }
}
