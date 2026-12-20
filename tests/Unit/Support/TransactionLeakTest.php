<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Support;

use Maatify\Verification\Tests\Support\TransactionLeak;
use PDO;
use PHPUnit\Framework\TestCase;

/** The leak detector must be able to say "leaked": a detector that cannot fail would make every guard built on it vacuous. */
final class TransactionLeakTest extends TestCase
{
    public function testAConnectionLeftInATransactionIsReportedAndRolledBack(): void
    {
        $leaky = $this->createMock(PDO::class);
        $leaky->method('inTransaction')->willReturn(true);
        $leaky->expects(self::once())->method('rollBack');

        self::assertTrue(TransactionLeak::rollBackAndReport($leaky));
    }

    public function testAConnectionOutsideATransactionIsNotReportedOrTouched(): void
    {
        $clean = $this->createMock(PDO::class);
        $clean->method('inTransaction')->willReturn(false);
        $clean->expects(self::never())->method('rollBack');

        self::assertFalse(TransactionLeak::rollBackAndReport($clean));
    }

    public function testOneLeakAmongSeveralConnectionsIsReported(): void
    {
        $clean = $this->createStub(PDO::class);
        $clean->method('inTransaction')->willReturn(false);
        $leaky = $this->createStub(PDO::class);
        $leaky->method('inTransaction')->willReturn(true);

        self::assertTrue(TransactionLeak::rollBackAndReport($clean, $leaky, $clean));
    }
}
