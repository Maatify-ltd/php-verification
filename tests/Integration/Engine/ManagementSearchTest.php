<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use DateTimeImmutable;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\VerificationSuccessDTO;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Management\Criteria\FlowSearchCriteria;
use Maatify\Verification\Management\Criteria\ScopeSearchCriteria;
use Maatify\Verification\Management\DTO\FlowListItemDTO;
use Maatify\Verification\Management\DTO\ScopeListItemDTO;
use Maatify\Verification\Management\Enum\FlowStatusEnum;
use Maatify\Verification\Management\Service\VerificationManagementQuery;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PDO;

/** The management search on the real database: every filter, the statuses, the guess budget and the paging. */
final class ManagementSearchTest extends EngineTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->build([Policies::email(), Policies::reset(), $this->vendor()]);
    }

    private function management(?PDO $pdo = null, VerificationPolicy ...$policies): VerificationManagementQuery
    {
        return VerificationFactory::managementFromPdo(
            $pdo ?? $this->pdo,
            new VerificationPolicyRegistry($policies === [] ? [Policies::email(), Policies::reset(), $this->vendor()] : array_values($policies)),
            $this->clock,
        );
    }

    /** A second actor type, with a shorter window than the customer policies. */
    private function vendor(): VerificationPolicy
    {
        return new VerificationPolicy(
            actorType: new ActorType('vendor'),
            purpose: new VerificationPurpose('email_verification'),
            codeKind: CodeKindEnum::Otp,
            codeLength: 6,
            ttlSeconds: 600,
            maxAttempts: 2,
            verificationFailureBudget: 2,
            failureBudgetWindowSeconds: 600,
            resendCooldownSchedule: [60],
            resendCooldownWindowSeconds: 3600,
        );
    }

    /** @return list<string> the actor ids of every matching flow, sorted */
    private function flowActors(FlowSearchCriteria $criteria, ?VerificationManagementQuery $management = null): array
    {
        $result = ($management ?? $this->management())->searchFlows($criteria);
        self::assertSame(count($result->data), $result->filtered, 'The page holds every match.');
        $ids = array_map(static fn(FlowListItemDTO $flow): string => $flow->actor->id, $result->data);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** @return list<string> */
    private function scopeActors(ScopeSearchCriteria $criteria, ?VerificationManagementQuery $management = null): array
    {
        $result = ($management ?? $this->management())->searchScopes($criteria);
        self::assertSame(count($result->data), $result->filtered, 'The page holds every match.');
        $ids = array_map(static fn(ScopeListItemDTO $scope): string => $scope->actor->id, $result->data);
        sort($ids, SORT_STRING);

        return $ids;
    }

    private function scope(string $id, ?VerificationManagementQuery $management = null): ScopeListItemDTO
    {
        $result = ($management ?? $this->management())->searchScopes(new ScopeSearchCriteria(actorId: $id, purpose: $this->email()));
        self::assertCount(1, $result->data);

        return $result->data[0];
    }

    private function reserve(string $id, IssuedCode $code): VerificationSuccessDTO
    {
        return $this->service->verify($this->actor($id), $this->email(), $code->reveal(), mode: ConsumeModeEnum::TransactionalConsume);
    }

    private function failTimes(string $id, IssuedCode $code, int $times): void
    {
        for ($i = 0; $i < $times; ++$i) {
            self::assertNotNull($this->thrown(fn() => $this->service->verify($this->actor($id), $this->email(), $this->wrong($code->reveal()))));
        }
    }

    /**
     * One flow in every status.
     *
     * @return array<string, list<string>> status value to actor ids
     */
    private function oneOfEachStatus(): array
    {
        $this->issued('expired');
        $this->reserve('unconfirmed', $this->issued('unconfirmed'));
        $this->clock->advance('+601 seconds');

        $consumed = $this->issued('consumed');
        $this->service->verify($this->actor('consumed'), $this->email(), $consumed->reveal());
        $this->failTimes('exhausted', $this->issued('exhausted'), 3);
        $this->issued('invalidated');
        $this->service->invalidateAllFor($this->actor('invalidated'));
        self::assertTrue($this->service->releaseIssuance($this->issued('released')));
        $this->issued('superseded');
        $this->clock->advance('+61 seconds');
        $this->issued('superseded');
        $this->reserve('reserved', $this->issued('reserved'));
        $this->started('started');
        $this->issued('issued');

        return [
            'pending' => ['issued', 'started', 'superseded'],
            'reserved' => ['reserved'],
            'consumed' => ['consumed'],
            'expired' => ['expired'],
            'exhausted' => ['exhausted'],
            'superseded' => ['superseded'],
            'invalidated' => ['invalidated'],
            'released' => ['released'],
            'consume_unconfirmed' => ['unconfirmed'],
        ];
    }

    public function testEveryStatusIsSearchableAndReportedAsItWasAskedFor(): void
    {
        $expected = $this->oneOfEachStatus();
        $all = 0;

        foreach (FlowStatusEnum::cases() as $status) {
            $result = $this->management()->searchFlows(new FlowSearchCriteria(statuses: [$status]));
            $ids = array_map(static fn(FlowListItemDTO $flow): string => $flow->actor->id, $result->data);
            sort($ids, SORT_STRING);

            self::assertSame($expected[$status->value], $ids, $status->value);
            self::assertSame(
                array_fill(0, count($ids), $status),
                array_map(static fn(FlowListItemDTO $flow): FlowStatusEnum => $flow->status, $result->data),
                $status->value,
            );
            $all += $result->filtered;
        }

        self::assertSame($this->countRows(Tables::LEDGER), $all, 'Every flow has exactly one status.');
        self::assertSame(['expired', 'issued', 'started', 'superseded', 'unconfirmed'], $this->flowActors(new FlowSearchCriteria(
            statuses: [FlowStatusEnum::Pending, FlowStatusEnum::Expired, FlowStatusEnum::ConsumeUnconfirmed],
        )));
    }

    public function testAStatusAgreesWithWhatLatestFlowCallsLive(): void
    {
        $this->oneOfEachStatus();

        foreach (['expired', 'unconfirmed', 'consumed', 'exhausted', 'invalidated', 'released', 'superseded', 'reserved', 'started', 'issued'] as $id) {
            $latest = $this->service->latestFlow($this->actor($id), $this->email());
            self::assertNotNull($latest);
            $item = $this->management()->searchFlows(new FlowSearchCriteria(flowId: $latest->flowId))->data[0];
            $live = in_array($item->status, [FlowStatusEnum::Pending, FlowStatusEnum::Reserved], true);

            self::assertSame([$latest->live, $latest->flowAttemptsRemaining], [$live, $item->flowAttemptsRemaining], $id);
        }
    }

    public function testAnExpiredRowThatNoWriteHasEndedReadsAsExpiredWithNoRecordedEnd(): void
    {
        $this->issued();
        $this->clock->advance('+600 seconds');

        $flow = $this->management()->searchFlows(new FlowSearchCriteria())->data[0];

        self::assertSame([FlowStatusEnum::Expired, null], [$flow->status, $flow->endedAt]);
        self::assertSame('active', $this->rows('SELECT `state` FROM `' . Tables::LEDGER . '`')[0]['state']);
    }

    public function testNothingTellsAFlowWithACodeFromOneWithout(): void
    {
        $with = $this->service->startFlow($this->actor('with'), $this->reset());
        $without = $this->service->startFlow($this->actor('without'), $this->reset());
        self::assertInstanceOf(\Maatify\Verification\DTO\StartedDTO::class, $with);
        self::assertInstanceOf(\Maatify\Verification\DTO\StartedDTO::class, $without);
        $this->service->materialize($with->flowId);
        $this->service->prepareWithoutCode($without->flowId);

        $items = [];

        foreach ($this->management()->searchFlows(new FlowSearchCriteria())->data as $flow) {
            $items[] = array_diff_key($flow->jsonSerialize(), ['flowId' => 0, 'actorId' => 0]);
        }

        self::assertCount(2, $items);
        self::assertEquals($items[0], $items[1]);
    }

    public function testTheIdentityFilters(): void
    {
        foreach (['a_1', 'ab1', '42', '421'] as $id) {
            $this->issued($id);
        }

        $this->service->issue($this->actor('42'), $this->reset());
        $this->service->issue($this->actor('7', 'vendor'), $this->email());

        self::assertSame(['7'], $this->flowActors(new FlowSearchCriteria(actorType: new ActorType('vendor'))));
        self::assertSame(['42', '42'], $this->flowActors(new FlowSearchCriteria(actorId: '42')));
        self::assertSame(['42', '42', '421'], $this->flowActors(new FlowSearchCriteria(actorIdPrefix: '42')));
        self::assertSame(['a_1'], $this->flowActors(new FlowSearchCriteria(actorIdPrefix: 'a_')), 'The underscore is not a wildcard.');
        self::assertSame(['42'], $this->flowActors(new FlowSearchCriteria(purpose: $this->reset())));
        self::assertSame([], $this->flowActors(new FlowSearchCriteria(actorId: 'A_1')), 'Ids are byte-exact.');
        self::assertSame(['42'], $this->flowActors(new FlowSearchCriteria(actorType: new ActorType('customer'), actorId: '42', purpose: $this->email())));

        self::assertSame(['7'], $this->scopeActors(new ScopeSearchCriteria(actorType: new ActorType('vendor'))));
        self::assertSame(['a_1'], $this->scopeActors(new ScopeSearchCriteria(actorIdPrefix: 'a_')));
        self::assertSame(['42', '42'], $this->scopeActors(new ScopeSearchCriteria(actorId: '42')));
        self::assertSame(['42'], $this->scopeActors(new ScopeSearchCriteria(purpose: $this->reset())));

        $filtered = $this->management()->searchFlows(new FlowSearchCriteria(actorId: '421'));
        self::assertSame([6, 1], [$filtered->total, $filtered->filtered]);
    }

    public function testTheTimeWindowsIncludeTheirStartAndNotTheirEnd(): void
    {
        $first = $this->clock->now();
        $this->issued('first');
        $this->clock->advance('+100 seconds');
        $second = $this->clock->now();
        $this->issued('second');
        $this->service->invalidateAllFor($this->actor('second'));

        self::assertSame(['second'], $this->flowActors(new FlowSearchCriteria(createdFrom: $second)));
        self::assertSame(['first'], $this->flowActors(new FlowSearchCriteria(createdUntil: $second)));
        self::assertSame(['first'], $this->flowActors(new FlowSearchCriteria(createdFrom: $first, createdUntil: $second)));
        self::assertSame(['second'], $this->flowActors(new FlowSearchCriteria(expiresFrom: $second->modify('+600 seconds'))));
        self::assertSame(['first'], $this->flowActors(new FlowSearchCriteria(expiresUntil: $second->modify('+600 seconds'))));
        self::assertSame(['second'], $this->flowActors(new FlowSearchCriteria(endedFrom: $second)));
        self::assertSame(['second'], $this->flowActors(new FlowSearchCriteria(endedUntil: $second->modify('+1 microsecond'))));
        self::assertSame([], $this->flowActors(new FlowSearchCriteria(endedUntil: $second)));
        self::assertSame(['second'], $this->scopeActors(new ScopeSearchCriteria(createdFrom: $second)));
        self::assertSame(['first'], $this->scopeActors(new ScopeSearchCriteria(createdUntil: $second)));
        self::assertSame(
            ['second'],
            $this->flowActors(new FlowSearchCriteria(createdFrom: $second->setTimezone(new \DateTimeZone('Africa/Cairo')))),
            'A bound in another zone is the same instant.',
        );
    }

    public function testTheAttemptFilters(): void
    {
        $this->issued('none');
        $this->failTimes('one', $this->issued('one'), 1);
        $this->failTimes('three', $this->issued('three'), 3);

        self::assertSame(['none'], $this->flowActors(new FlowSearchCriteria(maxAttemptsUsed: 0)));
        self::assertSame(['one', 'three'], $this->flowActors(new FlowSearchCriteria(minAttemptsUsed: 1)));
        self::assertSame(['one'], $this->flowActors(new FlowSearchCriteria(minAttemptsUsed: 1, maxAttemptsUsed: 2)));

        $three = $this->management()->searchFlows(new FlowSearchCriteria(actorId: 'three'))->data[0];
        self::assertSame([3, 3, 0], [$three->flowAttemptsUsed, $three->maxAttempts, $three->flowAttemptsRemaining]);
    }

    public function testPagingAndSorting(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $id) {
            $this->issued($id);
            $this->clock->advance('+1 second');
        }

        $page = fn(PageRequest $request): array => array_map(
            static fn(FlowListItemDTO $flow): string => $flow->actor->id,
            $this->management()->searchFlows(new FlowSearchCriteria($request))->data,
        );

        $first = $this->management()->searchFlows(new FlowSearchCriteria(new PageRequest(perPage: 2)));
        self::assertSame([5, 5, 1, 2, 3, true, false, 'id'], [$first->total, $first->filtered, $first->page, $first->perPage, $first->totalPages, $first->hasNext, $first->hasPrevious, $first->sortBy]);

        self::assertSame(['e', 'd'], $page(new PageRequest(perPage: 2)), 'Newest first.');
        self::assertSame(['c', 'b'], $page(new PageRequest(page: 2, perPage: 2)));
        self::assertSame(['a'], $page(new PageRequest(page: 3, perPage: 2)));
        self::assertSame(['e', 'd'], $page(new PageRequest(page: 9, perPage: 2)), 'A page past the last one reads as the first.');
        self::assertSame(['a', 'b'], $page(new PageRequest(perPage: 2, sortBy: 'created_at', sortDirection: 'asc')));
        self::assertSame(['e', 'd'], $page(new PageRequest(perPage: 2, sortBy: 'expires_at', sortDirection: 'DESC')));
        self::assertSame(['e', 'd'], $page(new PageRequest(perPage: 2, sortBy: 'fingerprint')), 'An unknown key falls back to the default.');

        foreach (['id', 'created_at', 'expires_at', 'ended_at', 'flow_attempts'] as $key) {
            self::assertSame($key, $this->management()->searchFlows(new FlowSearchCriteria(new PageRequest(sortBy: $key)))->sortBy);
        }

        foreach (['id', 'created_at', 'actor_id'] as $key) {
            self::assertSame($key, $this->management()->searchScopes(new ScopeSearchCriteria(new PageRequest(sortBy: $key)))->sortBy);
        }

        $scopes = $this->management()->searchScopes(new ScopeSearchCriteria(new PageRequest(perPage: 2, sortBy: 'actor_id', sortDirection: 'ASC')));
        self::assertSame(['a', 'b'], array_map(static fn(ScopeListItemDTO $scope): string => $scope->actor->id, $scopes->data));
        self::assertSame([5, 5, 3], [$scopes->total, $scopes->filtered, $scopes->totalPages]);
        self::assertSame(200, $this->management()->searchFlows(new FlowSearchCriteria(new PageRequest(perPage: 5000)))->perPage);
        self::assertSame(20, $this->management()->searchScopes(new ScopeSearchCriteria())->perPage);
    }

    public function testAnEmptyDatabaseGivesEmptyPages(): void
    {
        $flows = $this->management()->searchFlows(new FlowSearchCriteria());
        $scopes = $this->management()->searchScopes(new ScopeSearchCriteria(budgetExhausted: true));

        self::assertSame([[], 0, 0], [$flows->data, $flows->total, $flows->filtered]);
        self::assertSame([[], 0, 0], [$scopes->data, $scopes->total, $scopes->filtered]);
    }

    public function testALiveFlowFilterFollowsTheClock(): void
    {
        $this->issued('waiting');
        $this->reserve('held', $this->issued('held'));
        $this->issued('gone');
        $this->service->invalidateAllFor($this->actor('gone'));

        self::assertSame(['held', 'waiting'], $this->scopeActors(new ScopeSearchCriteria(hasLiveFlow: true)));
        self::assertSame(['gone'], $this->scopeActors(new ScopeSearchCriteria(hasLiveFlow: false)));

        $this->clock->advance('+31 seconds');
        self::assertSame(['waiting'], $this->scopeActors(new ScopeSearchCriteria(hasLiveFlow: true)), 'A reservation that ran out.');
        self::assertTrue($this->scope('waiting')->hasLiveFlow);
        self::assertFalse($this->scope('held')->hasLiveFlow);

        $this->clock->advance('+570 seconds');
        self::assertSame([], $this->scopeActors(new ScopeSearchCriteria(hasLiveFlow: true)));
    }

    /** Asserts that the listed guess budget is the one `inspect` reports, and that both filters select by it. */
    private function assertBudgetAgrees(string $when, string ...$ids): void
    {
        $exhausted = [];

        foreach ($ids as $id) {
            $listed = $this->scope($id);
            self::assertSame($this->service->inspect($this->actor($id), $this->email())->exhausted, $listed->budgetExhausted, $when . ': ' . $id);

            if ($listed->budgetExhausted === true) {
                $exhausted[] = $id;
            }

            for ($minimum = 1; $minimum <= 6; ++$minimum) {
                self::assertSame(
                    $listed->failedAttempts >= $minimum,
                    in_array($id, $this->scopeActors(new ScopeSearchCriteria(minFailedAttempts: $minimum)), true),
                    $when . ': ' . $id . ' at ' . $minimum,
                );
            }
        }

        $others = array_values(array_diff($ids, $exhausted));
        sort($exhausted, SORT_STRING);
        sort($others, SORT_STRING);
        self::assertSame($exhausted, $this->scopeActors(new ScopeSearchCriteria(budgetExhausted: true, purpose: $this->email())), $when);
        self::assertSame($others, $this->scopeActors(new ScopeSearchCriteria(budgetExhausted: false, purpose: $this->email())), $when);
    }

    public function testTheGuessBudgetIsTheOneTheServiceEnforces(): void
    {
        $this->failTimes('spent', $this->issued('spent'), 3);
        $this->failTimes('some', $this->issued('some'), 2);
        $this->issued('clean');
        $held = $this->issued('reset');
        $this->failTimes('reset', $held, 2);
        $this->clock->advance('+61 seconds');
        $this->failTimes('spent', $this->issued('spent'), 2);
        $reserved = $this->reserve('reset', $held);

        $spent = $this->scope('spent');
        self::assertSame([5, 5, true], [$spent->failedAttempts, $spent->failureBudget, $spent->budgetExhausted]);
        self::assertSame(2, $this->scope('reset')->failedAttempts);
        $this->assertBudgetAgrees('before the confirmation', 'spent', 'some', 'clean', 'reset');

        $reservation = $reserved->reservation;
        self::assertNotNull($reservation);
        $this->pdo->beginTransaction();
        $this->service->finalizeConsumption($reservation);
        $this->pdo->commit();

        // The confirmed consumption resets the budget at the next write; the reads apply it at once.
        self::assertSame(2, $this->intCol($this->scopeRow('reset'), 'failure_total'));
        self::assertSame(0, $this->intCol($this->scopeRow('reset'), 'failure_base'));
        self::assertSame(0, $this->scope('reset')->failedAttempts);
        $this->assertBudgetAgrees('after the confirmation', 'spent', 'some', 'clean', 'reset');

        $this->clock->advance('+3538 seconds');
        self::assertTrue($this->scope('spent')->budgetExhausted, 'One second of the window is left.');
        $this->assertBudgetAgrees('at the end of the window', 'spent', 'some', 'clean', 'reset');

        $this->clock->advance('+1 second');
        self::assertSame(0, $this->scope('spent')->failedAttempts);
        $this->assertBudgetAgrees('after the window', 'spent', 'some', 'clean', 'reset');
    }

    public function testEachPolicyHasItsOwnBudgetAndWindow(): void
    {
        $vendor = $this->actor('7', 'vendor');
        $outcome = $this->service->issue($vendor, $this->email());
        self::assertInstanceOf(\Maatify\Verification\DTO\IssuedDTO::class, $outcome);

        for ($i = 0; $i < 2; ++$i) {
            $this->thrown(fn() => $this->service->verify($vendor, $this->email(), $this->wrong($outcome->code->reveal())));
        }

        $this->failTimes('42', $this->issued(), 2);

        self::assertSame(['7'], $this->scopeActors(new ScopeSearchCriteria(budgetExhausted: true)));
        self::assertSame(['42'], $this->scopeActors(new ScopeSearchCriteria(budgetExhausted: false)));

        $this->clock->advance('+600 seconds');
        self::assertSame([], $this->scopeActors(new ScopeSearchCriteria(budgetExhausted: true)), 'The vendor window is over.');
        self::assertSame(['42'], $this->scopeActors(new ScopeSearchCriteria(minFailedAttempts: 2)));
    }

    public function testAScopeWithoutARegisteredPolicyHasNoBudgetAndMatchesNeitherBudgetFilter(): void
    {
        $this->service->issue($this->actor('other'), $this->reset());
        $this->issued('known');
        $management = $this->management(null, Policies::email());

        $listed = $management->searchScopes(new ScopeSearchCriteria(actorId: 'other'))->data[0];

        self::assertSame([null, null, null, true], [$listed->failedAttempts, $listed->failureBudget, $listed->budgetExhausted, $listed->hasLiveFlow]);
        self::assertSame(['known'], $this->scopeActors(new ScopeSearchCriteria(budgetExhausted: false), $management));
        self::assertSame([], $this->scopeActors(new ScopeSearchCriteria(budgetExhausted: true), $management));
        self::assertSame(['known', 'other'], $this->scopeActors(new ScopeSearchCriteria(), $management));
    }

    public function testEveryFilterPreparesOnTheServerToo(): void
    {
        $this->oneOfEachStatus();
        $native = IntegrationDatabase::connect();
        $native->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $from = new DateTimeImmutable('2000-01-01 00:00:00 UTC');
        $until = new DateTimeImmutable('2100-01-01 00:00:00 UTC');

        $flows = new FlowSearchCriteria(
            actorType: new ActorType('customer'),
            actorIdPrefix: 'r',
            purpose: $this->email(),
            statuses: FlowStatusEnum::cases(),
            createdFrom: $from,
            createdUntil: $until,
            expiresFrom: $from,
            expiresUntil: $until,
            minAttemptsUsed: 0,
            maxAttemptsUsed: 9,
        );
        $scopes = new ScopeSearchCriteria(
            actorType: new ActorType('customer'),
            actorIdPrefix: 'r',
            purpose: $this->email(),
            createdFrom: $from,
            createdUntil: $until,
            hasLiveFlow: true,
            budgetExhausted: false,
            minFailedAttempts: 1,
        );

        self::assertSame(['released', 'reserved'], $this->flowActors($flows, $this->management($native)));
        self::assertSame(['reserved'], $this->scopeActors(new ScopeSearchCriteria(actorIdPrefix: 'r', hasLiveFlow: true), $this->management($native)));
        self::assertSame([], $this->scopeActors($scopes, $this->management($native)));
    }

    public function testASearchWritesNothingAndWaitsForNoLock(): void
    {
        $this->oneOfEachStatus();
        $before = $this->everything();
        $holder = $this->holdScopeLocks();
        $reader = IntegrationDatabase::connect();
        $reader->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->management($reader)->searchFlows(new FlowSearchCriteria());
        $this->management($reader)->searchScopes(new ScopeSearchCriteria(budgetExhausted: true));
        $holder->rollBack();

        self::assertSame($before, $this->everything());
    }

    /** @return list<array<string, mixed>> */
    private function everything(): array
    {
        return [
            ...$this->rows('SELECT * FROM `' . Tables::SCOPES . '` ORDER BY `id`'),
            ...$this->rows('SELECT * FROM `' . Tables::LEDGER . '` ORDER BY `id`'),
        ];
    }
}
