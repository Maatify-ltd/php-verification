<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Repository\Pdo;

use Closure;
use DateTimeImmutable;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Management\Criteria\FlowSearchCriteria;
use Maatify\Verification\Management\Criteria\ScopeSearchCriteria;
use Maatify\Verification\Management\DTO\FlowListItemDTO;
use Maatify\Verification\Management\DTO\ScopeListItemDTO;
use Maatify\Verification\Management\Enum\FlowStatusEnum;
use Maatify\Verification\Repository\Pdo\Column;
use Maatify\Verification\Repository\Pdo\Connection;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Repository\Pdo\Timestamp;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PDO;

/**
 * Named SQL of the management search. Every page is read through the shared paginator of
 * `maatify/php-persistence`; this class owns only what is searched and how a row reads. Plain reads: no lock, no
 * write, no transaction of its own.
 *
 * A status is worked out twice, in SQL to filter ({@see self::statusPredicate()}) and in PHP to report
 * ({@see self::statusAt()}); the two sit together so that they change together.
 *
 * @internal
 */
final readonly class ManagementQueryRepository
{
    private const int DEFAULT_PER_PAGE = 20;

    private const int MAX_PER_PAGE = 200;

    public function __construct(private PDO $pdo)
    {
        Connection::requireExceptionMode($pdo);
    }

    /** @return PageResultDTO<FlowListItemDTO> */
    public function searchFlows(FlowSearchCriteria $criteria, DateTimeImmutable $now): PageResultDTO
    {
        $conditions = new SqlConditions();
        $this->scopeConditions($conditions, $criteria->actorType, $criteria->actorId, $criteria->actorIdPrefix, $criteria->purpose);

        if ($criteria->flowId !== null) {
            $conditions->add('l.`id` = ' . $conditions->bind($criteria->flowId->value));
        }

        if ($criteria->statuses !== null) {
            $any = [];

            foreach ($criteria->statuses as $status) {
                $any[] = $this->statusPredicate($conditions, $status, $now);
            }

            $conditions->add('(' . implode(' OR ', $any) . ')');
        }

        $conditions->window('l.`created_at`', $criteria->createdFrom, $criteria->createdUntil);
        $conditions->window('l.`expires_at`', $criteria->expiresFrom, $criteria->expiresUntil);
        $conditions->window('l.`ended_at`', $criteria->endedFrom, $criteria->endedUntil);

        if ($criteria->minAttemptsUsed !== null) {
            $conditions->add('l.`flow_attempts` >= ' . $conditions->bind($criteria->minAttemptsUsed));
        }

        if ($criteria->maxAttemptsUsed !== null) {
            $conditions->add('l.`flow_attempts` <= ' . $conditions->bind($criteria->maxAttemptsUsed));
        }

        $ledger = ' FROM `' . Tables::LEDGER . '` l';
        $from = $ledger . ' INNER JOIN `' . Tables::SCOPES . '` s ON s.`id` = l.`scope_id`';
        $where = $conditions->where();

        $descriptor = new PdoPaginationQueryDescriptor(
            // Every flow has a scope, so the join adds nothing to the count of all of them.
            totalSql: 'SELECT COUNT(*)' . $ledger,
            totalParams: [],
            filteredCountSql: 'SELECT COUNT(*)' . $from . $where,
            filteredCountParams: $conditions->params(),
            dataSql: 'SELECT l.`id`, l.`state`, l.`created_at`, l.`expires_at`, l.`ended_at`, l.`flow_attempts`, '
                . 'l.`max_attempts`, l.`consume_until`, s.`actor_type`, s.`actor_id`, s.`purpose`' . $from . $where,
            dataParams: $conditions->params(),
        );

        $config = self::config([
            'id' => 'l.id',
            'created_at' => 'l.created_at',
            'expires_at' => 'l.expires_at',
            'ended_at' => 'l.ended_at',
            'flow_attempts' => 'l.flow_attempts',
            'actor_id' => 's.actor_id',
        ]);

        return (new PdoPaginator())->paginate(
            $this->pdo,
            $descriptor,
            $criteria->pageRequest,
            $config,
            static fn(array $row): FlowListItemDTO => new FlowListItemDTO(
                new FlowId(Column::int($row, 'id')),
                new ActorKey(new ActorType(Column::string($row, 'actor_type')), Column::string($row, 'actor_id')),
                new VerificationPurpose(Column::string($row, 'purpose')),
                self::statusAt(
                    Column::enum($row, 'state', FlowStateEnum::class),
                    Column::time($row, 'expires_at'),
                    Column::nullableTime($row, 'consume_until'),
                    $now,
                ),
                Column::time($row, 'created_at'),
                Column::time($row, 'expires_at'),
                Column::nullableTime($row, 'ended_at'),
                Column::int($row, 'flow_attempts'),
                Column::int($row, 'max_attempts'),
            ),
        );
    }

    /**
     * @param list<VerificationPolicy> $policies
     * @param Closure(ScopeRowDTO, ?int, bool): ScopeListItemDTO $item The scope row, the highest budget mark of its
     *     consumed flows, and whether it has a live flow.
     *
     * @return PageResultDTO<ScopeListItemDTO>
     */
    public function searchScopes(ScopeSearchCriteria $criteria, array $policies, DateTimeImmutable $now, Closure $item): PageResultDTO
    {
        $conditions = new SqlConditions();
        $this->scopeConditions($conditions, $criteria->actorType, $criteria->actorId, $criteria->actorIdPrefix, $criteria->purpose);
        $conditions->window('s.`created_at`', $criteria->createdFrom, $criteria->createdUntil);

        if ($criteria->hasLiveFlow !== null) {
            $conditions->add(($criteria->hasLiveFlow ? '' : 'NOT ') . $this->liveFlowExists($conditions, $now));
        }

        if ($criteria->budgetExhausted !== null) {
            $this->budgetCondition(
                $conditions,
                $policies,
                $now,
                $criteria->budgetExhausted ? '>=' : '<',
                static fn(VerificationPolicy $policy): int => $policy->verificationFailureBudget,
            );
        }

        if ($criteria->minCountedAttempts !== null) {
            $minimum = $criteria->minCountedAttempts;
            $this->budgetCondition($conditions, $policies, $now, '>=', static fn(VerificationPolicy $policy): int => $minimum);
        }

        if ($criteria->maxCountedAttempts !== null) {
            $maximum = $criteria->maxCountedAttempts;
            $this->budgetCondition($conditions, $policies, $now, '<=', static fn(VerificationPolicy $policy): int => $maximum);
        }

        $from = ' FROM `' . Tables::SCOPES . '` s';
        $where = $conditions->where();

        // The page carries two more columns than the counts, with placeholders of their own.
        $live = new SqlConditions('live');
        $liveColumn = $this->liveFlowExists($live, $now);
        $order = new SqlConditions('order');
        $countedColumn = $this->countedColumn($order, $policies, $now);

        $descriptor = new PdoPaginationQueryDescriptor(
            totalSql: 'SELECT COUNT(*)' . $from,
            totalParams: [],
            filteredCountSql: 'SELECT COUNT(*)' . $from . $where,
            filteredCountParams: $conditions->params(),
            dataSql: 'SELECT s.`id`, s.`actor_type`, s.`actor_id`, s.`purpose`, s.`latest_flow_id`, s.`failure_total`, '
                . 's.`failure_base`, s.`failure_window_started_at`, s.`created_at`, '
                . '(SELECT MAX(m.`budget_mark`) ' . self::consumedFlows() . ') AS `consumed_mark`, '
                . $liveColumn . ' AS `has_live_flow`, ' . $countedColumn . ' AS `counted_attempts`' . $from . $where,
            dataParams: [...$conditions->params(), ...$live->params(), ...$order->params()],
        );

        $config = self::config([
            'id' => 's.id',
            'created_at' => 's.created_at',
            'actor_id' => 's.actor_id',
            'counted_attempts' => 'counted_attempts',
        ]);

        return (new PdoPaginator())->paginate(
            $this->pdo,
            $descriptor,
            $criteria->pageRequest,
            $config,
            static fn(array $row): ScopeListItemDTO => $item(
                new ScopeRowDTO(
                    Column::int($row, 'id'),
                    Column::string($row, 'actor_type'),
                    Column::string($row, 'actor_id'),
                    Column::string($row, 'purpose'),
                    Column::nullableInt($row, 'latest_flow_id'),
                    Column::int($row, 'failure_total'),
                    Column::int($row, 'failure_base'),
                    Column::nullableTime($row, 'failure_window_started_at'),
                    Column::time($row, 'created_at'),
                ),
                Column::nullableInt($row, 'consumed_mark'),
                Column::int($row, 'has_live_flow') === 1,
            ),
        );
    }

    /**
     * Newest first unless the request says otherwise; the id breaks ties.
     *
     * @param non-empty-array<non-empty-string, non-empty-string> $sorts
     */
    private static function config(array $sorts): PaginationConfig
    {
        return new PaginationConfig(
            sortWhitelist: new SortWhitelist($sorts),
            defaultSortBy: 'id',
            defaultSortDirection: SortDirectionEnum::Desc,
            tieBreakerSortBy: 'id',
            tieBreakerDirection: SortDirectionEnum::Desc,
            defaultPerPage: self::DEFAULT_PER_PAGE,
            minPerPage: 1,
            maxPerPage: self::MAX_PER_PAGE,
        );
    }

    /** The filters on the scope columns, which both searches share; the scope table is `s`. */
    private function scopeConditions(
        SqlConditions $conditions,
        ?ActorType $actorType,
        ?string $actorId,
        ?string $actorIdPrefix,
        ?VerificationPurpose $purpose,
    ): void {
        if ($actorType !== null) {
            $conditions->add('s.`actor_type` = ' . $conditions->bind($actorType->value));
        }

        if ($actorId !== null) {
            $conditions->add('s.`actor_id` = ' . $conditions->bind($actorId));
        }

        if ($actorIdPrefix !== null) {
            // `_` is part of the actor id alphabet and a LIKE wildcard, so the prefix is escaped.
            $conditions->add(
                's.`actor_id` LIKE ' . $conditions->bind(strtr($actorIdPrefix, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%') . " ESCAPE '!'",
            );
        }

        if ($purpose !== null) {
            $conditions->add('s.`purpose` = ' . $conditions->bind($purpose->value));
        }
    }

    /** The flows of the status at `$now`; the ledger table is `l`. */
    private function statusPredicate(SqlConditions $conditions, FlowStatusEnum $status, DateTimeImmutable $now): string
    {
        $at = Timestamp::toStorage($now);
        // A closure: a value is bound only where its placeholder is written.
        $waiting = static fn(): string => 'l.`state` IN (' . $conditions->bind(FlowStateEnum::Open->value) . ', '
            . $conditions->bind(FlowStateEnum::Active->value) . ')';
        $stored = static fn(FlowStateEnum $state): string => 'l.`state` = ' . $conditions->bind($state->value);

        return match ($status) {
            FlowStatusEnum::Pending => '(' . $waiting() . ' AND l.`expires_at` > ' . $conditions->bind($at) . ')',
            FlowStatusEnum::Reserved => '(' . $stored(FlowStateEnum::Consuming) . ' AND l.`consume_until` > ' . $conditions->bind($at) . ')',
            FlowStatusEnum::Expired => '(' . $stored(FlowStateEnum::Expired) . ' OR (' . $waiting() . ' AND l.`expires_at` <= ' . $conditions->bind($at) . '))',
            FlowStatusEnum::ConsumeUnconfirmed => '(' . $stored(FlowStateEnum::ConsumeUnconfirmed) . ' OR (' . $stored(FlowStateEnum::Consuming)
                . ' AND l.`consume_until` <= ' . $conditions->bind($at) . '))',
            FlowStatusEnum::Consumed => $stored(FlowStateEnum::Consumed),
            FlowStatusEnum::Exhausted => $stored(FlowStateEnum::Exhausted),
            FlowStatusEnum::Superseded => $stored(FlowStateEnum::Superseded),
            FlowStatusEnum::Invalidated => $stored(FlowStateEnum::Invalidated),
            FlowStatusEnum::Released => $stored(FlowStateEnum::Released),
        };
    }

    /** The status of a stored row at `$now`, by the same rules as {@see self::statusPredicate()}. */
    private static function statusAt(FlowStateEnum $state, DateTimeImmutable $expiresAt, ?DateTimeImmutable $consumeUntil, DateTimeImmutable $now): FlowStatusEnum
    {
        return match ($state) {
            FlowStateEnum::Open, FlowStateEnum::Active => $expiresAt > $now ? FlowStatusEnum::Pending : FlowStatusEnum::Expired,
            FlowStateEnum::Consuming => $consumeUntil !== null && $consumeUntil > $now ? FlowStatusEnum::Reserved : FlowStatusEnum::ConsumeUnconfirmed,
            FlowStateEnum::Consumed => FlowStatusEnum::Consumed,
            FlowStateEnum::Expired => FlowStatusEnum::Expired,
            FlowStateEnum::Exhausted => FlowStatusEnum::Exhausted,
            FlowStateEnum::Superseded => FlowStatusEnum::Superseded,
            FlowStateEnum::Invalidated => FlowStatusEnum::Invalidated,
            FlowStateEnum::Released => FlowStatusEnum::Released,
            FlowStateEnum::ConsumeUnconfirmed => FlowStatusEnum::ConsumeUnconfirmed,
        };
    }

    /** The scope `s` has a flow that `inspect` would show as live at `$now`. */
    private function liveFlowExists(SqlConditions $conditions, DateTimeImmutable $now): string
    {
        $at = Timestamp::toStorage($now);

        return 'EXISTS (SELECT 1 FROM `' . Tables::LEDGER . '` f WHERE f.`scope_id` = s.`id` AND f.`active_slot` IS NOT NULL '
            . 'AND f.`expires_at` > ' . $conditions->bind($at) . ' AND (f.`state` <> ' . $conditions->bind(FlowStateEnum::Consuming->value)
            . ' OR f.`consume_until` > ' . $conditions->bind($at) . '))';
    }

    private static function consumedFlows(): string
    {
        return 'FROM `' . Tables::LEDGER . '` m WHERE m.`scope_id` = s.`id` AND m.`state` = \'' . FlowStateEnum::Consumed->value . '\'';
    }

    /**
     * Compares the attempts counted for the scope with a number that depends on its policy.
     *
     * @param list<VerificationPolicy> $policies
     * @param Closure(VerificationPolicy): int $limit
     */
    private function budgetCondition(SqlConditions $conditions, array $policies, DateTimeImmutable $now, string $operator, Closure $limit): void
    {
        $any = [];

        foreach ($policies as $policy) {
            $any[] = '(' . self::pairOf($conditions, $policy) . ' AND ' . self::countedAttempts($conditions, $policy, $now)
                . ' ' . $operator . ' ' . $conditions->bind($limit($policy)) . ')';
        }

        $conditions->add($any === [] ? '1 = 0' : '(' . implode(' OR ', $any) . ')');
    }

    /**
     * The attempts counted for the scope `s` under its policy, as the column the page can be sorted by; `NULL` for a
     * pair with no registered policy, which therefore sorts below every count.
     *
     * @param list<VerificationPolicy> $policies
     */
    private function countedColumn(SqlConditions $conditions, array $policies, DateTimeImmutable $now): string
    {
        $cases = [];

        foreach ($policies as $policy) {
            $cases[] = 'WHEN ' . self::pairOf($conditions, $policy) . ' THEN ' . self::countedAttempts($conditions, $policy, $now);
        }

        return $cases === [] ? 'NULL' : 'CASE ' . implode(' ', $cases) . ' END';
    }

    /** The scope `s` is of the actor type and purpose of `$policy`. */
    private static function pairOf(SqlConditions $conditions, VerificationPolicy $policy): string
    {
        return 's.`actor_type` = ' . $conditions->bind($policy->actorType->value)
            . ' AND s.`purpose` = ' . $conditions->bind($policy->purpose->value);
    }

    /**
     * The attempts counted for the scope `s` under `$policy`: the rule of `GuessBudget` after its pending reset,
     * written in SQL. A pending reset leaves what was charged after the mark; otherwise the difference counts only
     * while the window that started is still running.
     */
    private static function countedAttempts(SqlConditions $conditions, VerificationPolicy $policy, DateTimeImmutable $now): string
    {
        $mark = 'COALESCE((SELECT MAX(m.`budget_mark`) ' . self::consumedFlows() . '), 0)';
        $cutoff = Timestamp::toStorage(Timestamp::before($now, $policy->failureBudgetWindowSeconds));

        return '(CASE WHEN ' . $mark . ' > s.`failure_base` THEN s.`failure_total` - LEAST(' . $mark . ', s.`failure_total`) '
            . 'WHEN s.`failure_window_started_at` > ' . $conditions->bind($cutoff) . ' THEN s.`failure_total` - s.`failure_base` '
            . 'ELSE 0 END)';
    }
}
