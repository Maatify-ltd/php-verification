<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\Exception\ScopeVanishedException;
use Maatify\Verification\Exception\VerificationInternalException;
use DateTimeImmutable;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PDO;
use PDOStatement;
use SensitiveParameter;

/**
 * Named SQL over `verification_scopes`: the lock point of every operation on a scope.
 *
 * Storage failures propagate as the original `PDOException`; this class converts nothing. Transactions belong
 * to the caller (the engine stages): `lock()` only means something inside one, because the row lock lasts until
 * that transaction ends.
 *
 * @internal
 */
final readonly class ScopeRepository
{
    private const COLUMNS = '`id`, `actor_type`, `actor_id`, `purpose`, `latest_flow_id`, `failure_total`, '
        . '`failure_base`, `failure_window_started_at`, `created_at`';

    /** No failure of the scope `s` is still counted, given the instant before which a window is over. */
    private const BUDGET_WINDOW_OVER = '(s.`failure_total` = s.`failure_base` OR s.`failure_window_started_at` IS NULL '
        . 'OR s.`failure_window_started_at` < ?) ';

    public function __construct(private PDO $pdo)
    {
        Connection::requireExceptionMode($pdo);
    }

    /** Plain read; takes no lock. */
    public function find(ActorKey $actor, VerificationPurpose $purpose): ?ScopeRowDTO
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `' . Tables::SCOPES . '` '
            . 'WHERE `actor_type` = :actor_type AND `actor_id` = :actor_id AND `purpose` = :purpose',
        );
        $statement->execute([
            'actor_type' => $actor->type->value,
            'actor_id' => $actor->id,
            'purpose' => $purpose->value,
        ]);

        return $this->hydrate(Column::row($statement->fetch(PDO::FETCH_ASSOC)));
    }

    /**
     * The ids of every scope of the actor, whatever the purpose, in the fixed order of their ids. Plain read.
     *
     * @return list<int>
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function idsOf(ActorKey $actor): array
    {
        $statement = $this->pdo->prepare(
            'SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `actor_type` = :actor_type AND `actor_id` = :actor_id ORDER BY `id` ASC',
        );
        $statement->execute(['actor_type' => $actor->type->value, 'actor_id' => $actor->id]);

        $ids = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = Column::exactInt($id) ?? throw new VerificationInternalException('The scopes table returned an unexpected id.');
        }

        return $ids;
    }

    /**
     * The purposes the actor has a scope for, in the fixed order of the scopes' ids. Plain read.
     *
     * @return list<VerificationPurpose>
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function purposesOf(ActorKey $actor): array
    {
        $statement = $this->pdo->prepare(
            'SELECT `purpose` FROM `' . Tables::SCOPES . '` WHERE `actor_type` = :actor_type AND `actor_id` = :actor_id ORDER BY `id` ASC',
        );
        $statement->execute(['actor_type' => $actor->type->value, 'actor_id' => $actor->id]);

        $purposes = [];

        while (($row = Column::row($statement->fetch(PDO::FETCH_ASSOC))) !== null) {
            $purposes[] = new VerificationPurpose(Column::string($row, 'purpose'));
        }

        return $purposes;
    }

    /**
     * Locks the scope row if no other transaction holds it (`SKIP LOCKED`); `null` when it is gone or locked
     * elsewhere, which a periodic purge treats alike: it leaves the scope for the next run.
     */
    public function lockByIdSkipLocked(int $scopeId): ?ScopeRowDTO
    {
        $statement = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM `' . Tables::SCOPES . '` WHERE `id` = :id FOR UPDATE SKIP LOCKED');
        $statement->execute(['id' => $scopeId]);

        return $this->hydrate(Column::row($statement->fetch(PDO::FETCH_ASSOC)));
    }

    /**
     * Up to `$limit` scopes above `$afterId` that nothing refers to any more and whose guess-budget window is over: no
     * ledger row, and either no failure to count, no window started, or a window that started before
     * `$windowStartedBefore`. Plain read, made before the transaction that deletes them: only
     * {@see self::lockPurgeable()} decides.
     *
     * @return array<int, array{string, string, string}> The actor type, actor id and purpose of each, by scope id.
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function purgeCandidates(DateTimeImmutable $windowStartedBefore, int $afterId, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT s.`id`, s.`actor_type`, s.`actor_id`, s.`purpose` FROM `' . Tables::SCOPES . '` s WHERE s.`id` > ? AND ' . self::BUDGET_WINDOW_OVER
            . 'AND NOT EXISTS (SELECT 1 FROM `' . Tables::LEDGER . '` l WHERE l.`scope_id` = s.`id`) '
            . 'ORDER BY s.`id` ASC LIMIT ' . $limit,
        );
        $statement->execute([$afterId, Timestamp::toStorage($windowStartedBefore)]);
        $candidates = [];

        while (($row = Column::row($statement->fetch(PDO::FETCH_ASSOC))) !== null) {
            $candidates[Column::int($row, 'id')] = [Column::string($row, 'actor_type'), Column::string($row, 'actor_id'), Column::string($row, 'purpose')];
        }

        return $candidates;
    }

    /**
     * Locks, skipping scopes another transaction holds, those of the given scopes that are still purgeable, by the
     * rule of {@see self::purgeCandidates()}.
     *
     * The rows are locked before anything is read plainly. The other order opens the transaction's snapshot first, and
     * with `innodb_snapshot_isolation` on the server then refuses to lock a scope that changed since. Under the locks
     * no flow can start, so the plain read of the ledger that follows is final.
     *
     * Each scope is found by its unique key, so that key is locked before the row, in the order {@see self::lock()}
     * takes them. Found by its id, only the row would be locked, and the delete would then wait for the key of a request
     * that is itself waiting for the row: a deadlock. One statement per scope, because a list of keys can lock others.
     *
     * @param array<int, array{string, string, string}> $candidates What {@see self::purgeCandidates()} returned.
     *
     * @return list<int>
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function lockPurgeable(array $candidates, DateTimeImmutable $windowStartedBefore): array
    {
        $lock = $this->pdo->prepare(
            'SELECT s.`id` FROM `' . Tables::SCOPES . '` s WHERE s.`actor_type` = ? AND s.`actor_id` = ? AND s.`purpose` = ? AND '
            . self::BUDGET_WINDOW_OVER . 'FOR UPDATE SKIP LOCKED',
        );
        $locked = [];

        foreach ($candidates as $key) {
            $lock->execute([...$key, Timestamp::toStorage($windowStartedBefore)]);
            $locked = [...$locked, ...self::ids($lock)];
        }

        if ($locked === []) {
            return [];
        }

        $referenced = $this->pdo->prepare(
            'SELECT DISTINCT `scope_id` FROM `' . Tables::LEDGER . '` WHERE `scope_id` IN (' . implode(', ', array_fill(0, count($locked), '?')) . ')',
        );
        $referenced->execute($locked);

        return array_values(array_diff($locked, self::ids($referenced)));
    }

    /**
     * @return list<int>
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    private static function ids(PDOStatement $statement): array
    {
        $ids = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = Column::exactInt($id) ?? throw new VerificationInternalException('The database returned an unexpected scope id.');
        }

        return $ids;
    }

    /**
     * Deletes the scope row, which the caller holds locked together with its unique key. The caller has checked that
     * nothing refers to it. Returns whether a row was deleted: `false` means no scope with this id existed.
     */
    public function delete(int $scopeId): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM `' . Tables::SCOPES . '` WHERE `id` = :id');
        $statement->execute(['id' => $scopeId]);

        return $statement->rowCount() === 1;
    }

    /**
     * Creates the scope row if it does not exist, then locks it (`SELECT ... FOR UPDATE`) and returns it.
     *
     * Creation is idempotent and race-safe: two connections inserting the same scope end with one row and the
     * same id: a connection blocked on the creating transaction resumes with the existing id after its commit, or
     * inserts its own row after its rollback. The statement never uses `INSERT IGNORE`, so a rejected value still
     * raises instead of vanishing.
     *
     * @throws ScopeVanishedException When the row is gone between the upsert and the lock (a purge in between); the
     *                                 engine re-runs the whole call in that case.
     */
    public function lock(ActorKey $actor, VerificationPurpose $purpose, DateTimeImmutable $now): ScopeRowDTO
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO `' . Tables::SCOPES . '` (`actor_type`, `actor_id`, `purpose`, `created_at`) '
            . 'VALUES (:actor_type, :actor_id, :purpose, :created_at) '
            . 'ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)',
        );
        $insert->execute([
            'actor_type' => $actor->type->value,
            'actor_id' => $actor->id,
            'purpose' => $purpose->value,
            'created_at' => Timestamp::toStorage($now),
        ]);

        $select = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM `' . Tables::SCOPES . '` WHERE `id` = :id FOR UPDATE');
        $select->execute(['id' => Connection::insertedId($this->pdo)]);

        return $this->hydrate(Column::row($select->fetch(PDO::FETCH_ASSOC)))
            ?? throw new ScopeVanishedException('The scope row vanished between creation and locking.');
    }

    /**
     * Locks an existing scope (`SELECT ... FOR UPDATE`) in the order {@see self::lock()} does: its unique key first and
     * its row next. `null` when it does not exist; nothing is created.
     *
     * For every operation that can run in the consumer's transaction, where a flow of the same scope can be started
     * next. With the row alone locked, that start would wait for the key of a request that is waiting for the row: a
     * deadlock.
     */
    public function lockExisting(ActorKey $actor, VerificationPurpose $purpose): ?ScopeRowDTO
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `' . Tables::SCOPES . '` '
            . 'WHERE `actor_type` = :actor_type AND `actor_id` = :actor_id AND `purpose` = :purpose FOR UPDATE',
        );
        $statement->execute([
            'actor_type' => $actor->type->value,
            'actor_id' => $actor->id,
            'purpose' => $purpose->value,
        ]);

        return $this->hydrate(Column::row($statement->fetch(PDO::FETCH_ASSOC)));
    }

    /**
     * Locks the row of an existing scope by its id (`SELECT ... FOR UPDATE`), and not its unique key; `null` when it no
     * longer exists. Only for a transaction the library owns and that never waits for the key afterwards; any other uses
     * {@see self::lockExisting()}.
     *
     * The operations that start from a flow id (`materialize`, `prepareWithoutCode`) find the flow without a lock, then
     * take the scope lock first, as the lock order requires, and re-read the flow under it.
     */
    public function lockById(int $scopeId): ?ScopeRowDTO
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `' . Tables::SCOPES . '` WHERE `id` = :id FOR UPDATE',
        );
        $statement->execute(['id' => $scopeId]);

        return $this->hydrate(Column::row($statement->fetch(PDO::FETCH_ASSOC)));
    }

    /**
     * Locks the unique key of a scope whose row the caller holds locked, unless another transaction holds it
     * (`SKIP LOCKED`). Returns whether the caller holds both now, as {@see self::delete()} needs.
     *
     * {@see self::lock()} takes the key first and the row next, so a transaction that holds the key may be waiting for
     * the caller's row: waiting for the key here, or deleting without it, would be a deadlock.
     */
    public function lockKeyOf(ScopeRowDTO $scope): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `actor_type` = ? AND `actor_id` = ? AND `purpose` = ? FOR UPDATE SKIP LOCKED',
        );
        $statement->execute([$scope->actorType, $scope->actorId, $scope->purpose]);

        return $statement->fetchAll() !== [];
    }

    /**
     * Stores the guess-budget counters computed by the engine under the scope lock.
     *
     * `$base` must not exceed `$total` (the schema refuses otherwise) and neither may decrease; the caller
     * derives both from the locked row, so a plain assignment is race-free. A `null` `$windowStartedAt` clears the
     * window, which is what a successful verification does when it resets the budget (an immediate one under an
     * eligibility-neutral policy does not).
     */
    public function writeBudget(int $scopeId, int $total, int $base, ?DateTimeImmutable $windowStartedAt): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::SCOPES . '` SET `failure_total` = :total, `failure_base` = :base, '
            . '`failure_window_started_at` = :started_at WHERE `id` = :id',
        );
        $statement->execute([
            'total' => $total,
            'base' => $base,
            'started_at' => $windowStartedAt === null ? null : Timestamp::toStorage($windowStartedAt),
            'id' => $scopeId,
        ]);
    }

    /**
     * Points the scope at its newest flow, which `latestFlow` reads; it is never a validity criterion. Returns whether the row **changed**: it
     * is `false` both for a missing scope and for a scope that already pointed at this flow, because MariaDB
     * counts changed rows, not matched ones.
     */
    public function setLatestFlow(int $scopeId, int $flowId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::SCOPES . '` SET `latest_flow_id` = :flow_id WHERE `id` = :id',
        );
        $statement->execute(['flow_id' => $flowId, 'id' => $scopeId]);

        return $statement->rowCount() === 1;
    }

    /** @param array<string, mixed>|null $row */
    private function hydrate(#[SensitiveParameter] ?array $row): ?ScopeRowDTO
    {
        if ($row === null) {
            return null;
        }

        return new ScopeRowDTO(
            Column::int($row, 'id'),
            Column::string($row, 'actor_type'),
            Column::string($row, 'actor_id'),
            Column::string($row, 'purpose'),
            Column::nullableInt($row, 'latest_flow_id'),
            Column::int($row, 'failure_total'),
            Column::int($row, 'failure_base'),
            Column::nullableTime($row, 'failure_window_started_at'),
            Column::time($row, 'created_at'),
        );
    }
}
