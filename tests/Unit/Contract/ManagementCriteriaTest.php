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
        self::assertSame([null, null, null], [$scopes->actorType, $scopes->budgetExhausted, $scopes->minFailedAttempts]);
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
        $scopes = new ScopeSearchCriteria(minFailedAttempts: 1);

        self::assertSame(0, $flows->maxAttemptsUsed);
        self::assertSame(1, $scopes->minFailedAttempts);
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
        yield 'no failed attempt' => [static fn() => new ScopeSearchCriteria(minFailedAttempts: 0)];
    }

    /** @param Closure(): mixed $make */
    #[DataProvider('refused')]
    public function testAMalformedFilterIsRefused(Closure $make): void
    {
        $this->expectException(InvalidValueException::class);
        $make();
    }
}
