<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\StartedDTO;

/**
 * Behavioral half of the single-time-source gate (G7): with the injected clock set years away from the database
 * server's real time, every stored and returned instant is the injected one, and a flow lives and expires by it.
 */
final class ClockSourceTest extends EngineTestCase
{
    public function testEveryStoredInstantIsTheInjectedOneNotTheDatabaseServers(): void
    {
        $databaseNow = $this->scalar('SELECT UTC_TIMESTAMP(6)');
        $injected = $this->clock->now();
        self::assertGreaterThan(60 * 86400, abs((new DateTimeImmutable($databaseNow, new DateTimeZone('UTC')))->getTimestamp() - $injected->getTimestamp()), 'The test clock must be far from the real time.');

        $outcome = $this->service->startFlow($this->actor(), $this->email());
        self::assertInstanceOf(StartedDTO::class, $outcome);
        $this->service->materialize($outcome->flowId);
        $this->service->invalidateAllFor($this->actor(), $this->email());

        $row = $this->flowRow($outcome->flowId);
        $format = static fn(DateTimeImmutable $at): string => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');

        self::assertSame($format($injected), $this->strCol($row, 'created_at'));
        self::assertSame($format($outcome->expiresAt), $this->strCol($row, 'expires_at'));
        self::assertSame($format($injected->modify('+600 seconds')), $this->strCol($row, 'expires_at'), 'The lifetime is added to the injected instant.');
        self::assertSame($format($injected), $this->strCol($row, 'ended_at'), 'An invalidation is stamped with the injected instant.');
        self::assertSame($this->scalar('SELECT COUNT(*) FROM `' . Tables::CODES . '`'), '1');
    }

    public function testAFlowExpiresWhenTheInjectedClockPassesItsEndNotWhenTheDatabaseDoes(): void
    {
        $issued = $this->issued();
        $this->clock->advance('+599 seconds');
        self::assertSame(['Maatify\Verification\Exception\InvalidVerificationCodeException'], [$this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $this->wrong($issued->reveal()), $issued->flowId))]);

        $this->clock->advance('+2 seconds');
        self::assertSame('Maatify\Verification\Exception\VerificationCodeExpiredException', $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal(), $issued->flowId)));
    }

    private function scalar(string $sql): string
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);
        $value = $statement->fetchColumn();

        return is_scalar($value) ? (string) $value : '';
    }
}
