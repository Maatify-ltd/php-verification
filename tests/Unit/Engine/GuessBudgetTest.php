<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Engine;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Service\GuessBudget;
use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\Tests\Support\Policies;
use PHPUnit\Framework\TestCase;

/**
 * The shared guess budget (design 3.7) as pure arithmetic over a scope row.
 */
final class GuessBudgetTest extends TestCase
{
    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-06-01 ' . $time, new DateTimeZone('UTC'));
    }

    private function scope(int $total, int $base, ?string $startedAt): ScopeRowDTO
    {
        return new ScopeRowDTO(1, 'customer', '42', 'email_verification', null, $total, $base, $startedAt === null ? null : $this->at($startedAt), $this->at('00:00:00'));
    }

    public function testTheCountIsTheDifferenceOfTheTwoMonotonicCounters(): void
    {
        self::assertSame(3, GuessBudget::count($this->scope(10, 7, '10:00:00'), Policies::email(), $this->at('10:30:00')));
    }

    public function testACountBecomesZeroOnceItsWindowHasEnded(): void
    {
        $scope = $this->scope(10, 7, '10:00:00');

        self::assertSame(3, GuessBudget::count($scope, Policies::email(), $this->at('10:59:59')));
        self::assertSame(0, GuessBudget::count($scope, Policies::email(), $this->at('11:00:00')), 'The window is half-open: it ends at start + length.');
    }

    public function testNoWindowMeansNoCount(): void
    {
        self::assertSame(0, GuessBudget::count($this->scope(4, 0, null), Policies::email(), $this->at('10:00:00')));
    }

    public function testExhaustionNeedsTheBudgetReachedInsideARunningWindow(): void
    {
        $policy = Policies::email(budget: 5);

        self::assertFalse(GuessBudget::isExhausted($this->scope(4, 0, '10:00:00'), $policy, $this->at('10:10:00')));
        self::assertTrue(GuessBudget::isExhausted($this->scope(5, 0, '10:00:00'), $policy, $this->at('10:10:00')));
        self::assertFalse(GuessBudget::isExhausted($this->scope(5, 0, '10:00:00'), $policy, $this->at('11:00:00')), 'A finished window frees the budget.');
    }

    public function testTheRetryAfterIsTheTimeLeftInTheWindowRoundedUp(): void
    {
        self::assertSame(1800, GuessBudget::retryAfterSeconds($this->scope(5, 0, '10:00:00'), Policies::email(), $this->at('10:30:00')));
        self::assertSame(1, GuessBudget::retryAfterSeconds($this->scope(5, 0, '10:00:00'), Policies::email(), $this->at('10:59:59.500000')));
    }

    public function testTheFirstFailureStartsTheWindowAndRebasesTheCounters(): void
    {
        $after = GuessBudget::afterFailure($this->scope(6, 6, null), Policies::email(), $this->at('10:00:00'));

        self::assertSame(['total' => 7, 'base' => 6], ['total' => $after['total'], 'base' => $after['base']]);
        self::assertEquals($this->at('10:00:00'), $after['startedAt']);
    }

    public function testAFailureInsideARunningWindowKeepsItsStartAndBase(): void
    {
        $after = GuessBudget::afterFailure($this->scope(8, 6, '10:00:00'), Policies::email(), $this->at('10:20:00'));

        self::assertSame(9, $after['total']);
        self::assertSame(6, $after['base']);
        self::assertEquals($this->at('10:00:00'), $after['startedAt']);
    }

    public function testAFailureAfterTheWindowEndedStartsANewOneFromTheCurrentTotal(): void
    {
        $after = GuessBudget::afterFailure($this->scope(8, 3, '10:00:00'), Policies::email(), $this->at('12:00:00'));

        self::assertSame(9, $after['total']);
        self::assertSame(8, $after['base'], 'The old window\'s failures no longer count; the counters never decrease.');
        self::assertEquals($this->at('12:00:00'), $after['startedAt']);
    }

    public function testTheCountersNeverDecreaseWhateverTheInput(): void
    {
        foreach ([[0, 0, null], [5, 5, '10:00:00'], [9, 2, '10:00:00'], [9, 2, '08:00:00']] as [$total, $base, $started]) {
            $after = GuessBudget::afterFailure($this->scope($total, $base, $started), Policies::email(), $this->at('10:10:00'));

            self::assertSame($total + 1, $after['total']);
            self::assertGreaterThanOrEqual($base, $after['base']);
            self::assertLessThanOrEqual($after['total'], $after['base']);
        }
    }
}
