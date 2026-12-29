<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Closure;
use DateTimeImmutable;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Management\Criteria\FlowSearchCriteria;
use Maatify\Verification\Management\Criteria\ScopeSearchCriteria;
use Maatify\Verification\Management\Enum\FlowStatusEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManagementCriteriaTest extends TestCase
{
    public function testEveryFilterIsOptional(): void
    {
        $flows = new FlowSearchCriteria();
        $scopes = new ScopeSearchCriteria();

        self::assertSame([null, null, null, null], [$flows->actorType, $flows->statuses, $flows->pageRequest->page, $flows->pageRequest->sortBy]);
        self::assertSame([null, null, null, null], [$scopes->actorType, $scopes->budgetExhausted, $scopes->minCountedAttempts, $scopes->maxCountedAttempts]);
    }

    public function testTheBoundaryValuesAreAccepted(): void
    {
        $from = new DateTimeImmutable('2026-06-01 10:00:00');
        $flows = new FlowSearchCriteria(
            actorId: str_repeat('a', 64),
            actorIdPrefix: 'A.b_c:-9',
            statuses: [FlowStatusEnum::Pending, FlowStatusEnum::Expired],
            createdFrom: $from,
            createdUntil: $from->modify('+1 microsecond'),
            minAttemptsUsed: 0,
            maxAttemptsUsed: 0,
        );
        $scopes = new ScopeSearchCriteria(minCountedAttempts: 1, maxCountedAttempts: 1);
        $none = new ScopeSearchCriteria(maxCountedAttempts: 0);
        $widest = new FlowSearchCriteria(
            createdFrom: new DateTimeImmutable('1000-01-01 00:00:00 UTC'),
            createdUntil: new DateTimeImmutable('9999-12-31 23:59:59.999999 UTC'),
        );

        self::assertSame(0, $flows->maxAttemptsUsed);
        self::assertSame([1, 1, 0], [$scopes->minCountedAttempts, $scopes->maxCountedAttempts, $none->maxCountedAttempts]);
        self::assertSame('9999', $widest->createdUntil?->format('Y'));
    }

    /** @return iterable<string, array{Closure(): mixed}> */
    public static function refused(): iterable
    {
        $at = new DateTimeImmutable('2026-06-01 10:00:00');

        yield 'empty actor id' => [static fn() => new FlowSearchCriteria(actorId: '')];
        yield 'actor id over 64 bytes' => [static fn() => new FlowSearchCriteria(actorId: str_repeat('a', 65))];
        yield 'wildcard in a prefix' => [static fn() => new FlowSearchCriteria(actorIdPrefix: '4%')];
        yield 'scope prefix with a space' => [static fn() => new ScopeSearchCriteria(actorIdPrefix: '4 ')];
        yield 'scope actor id with a newline' => [static fn() => new ScopeSearchCriteria(actorId: "42\n")];
        yield 'empty created window' => [static fn() => new FlowSearchCriteria(createdFrom: $at, createdUntil: $at)];
        yield 'reversed expires window' => [static fn() => new FlowSearchCriteria(expiresFrom: $at, expiresUntil: $at->modify('-1 second'))];
        yield 'empty ended window' => [static fn() => new FlowSearchCriteria(endedFrom: $at, endedUntil: $at)];
        yield 'empty scope window' => [static fn() => new ScopeSearchCriteria(createdFrom: $at, createdUntil: $at)];
        yield 'no status at all' => [static fn() => new FlowSearchCriteria(statuses: [])];
        yield 'a status as text' => [static fn() => new FlowSearchCriteria(statuses: ['pending'])]; // @phpstan-ignore argument.type
        yield 'negative minimum' => [static fn() => new FlowSearchCriteria(minAttemptsUsed: -1)];
        yield 'negative maximum' => [static fn() => new FlowSearchCriteria(maxAttemptsUsed: -1)];
        yield 'minimum above maximum' => [static fn() => new FlowSearchCriteria(minAttemptsUsed: 2, maxAttemptsUsed: 1)];
        yield 'no counted attempt' => [static fn() => new ScopeSearchCriteria(minCountedAttempts: 0)];
        yield 'negative counted maximum' => [static fn() => new ScopeSearchCriteria(maxCountedAttempts: -1)];
        yield 'counted minimum above maximum' => [static fn() => new ScopeSearchCriteria(minCountedAttempts: 2, maxCountedAttempts: 1)];
        yield 'a bound before year 1000' => [static fn() => new FlowSearchCriteria(createdFrom: new DateTimeImmutable('0999-12-31 23:59:59 UTC'))];
        yield 'a bound past year 9999 in UTC' => [static fn() => new FlowSearchCriteria(endedUntil: new DateTimeImmutable('9999-12-31 23:00:00 -05:00'))];
        yield 'a scope bound past year 9999' => [static fn() => new ScopeSearchCriteria(createdUntil: $at->setDate(12000, 1, 1))];
    }

    /** @param Closure(): mixed $make */
    #[DataProvider('refused')]
    public function testAMalformedFilterIsRefused(Closure $make): void
    {
        $this->expectException(InvalidValueException::class);
        $make();
    }
}
