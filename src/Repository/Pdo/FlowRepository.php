<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

use Maatify\Verification\DTO\FlowRowDTO;
use Maatify\Verification\DTO\LedgerEntryDTO;
use Maatify\Verification\Exception\VerificationInternalException;
use DateTimeImmutable;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Enum\FlowStateEnum;
use PDO;
use SensitiveParameter;

/**
 * Named SQL over the issuance ledger (one row per flow).
 *
 * Every transition is a conditional `UPDATE` whose `WHERE` names the state it moves from, so a stale caller
 * changes nothing and learns that from the `false` return; the database CHECK constraints then guarantee that
 * the state, the live slot and the end time move together. Reservation transitions are here too (`reserve`,
 * `finalize`, `restore`, `endDueReservations`, `markUnconfirmed`), each conditional on the state it leaves. Storage failures propagate as the original
 * `PDOException`; transactions belong to the caller.
 *
 * @internal
 */
final readonly class FlowRepository
{
    private const COLUMNS = '`id`, `scope_id`, `state`, `active_slot`, `created_at`, `expires_at`, `ended_at`, '
        . '`flow_attempts`, `max_attempts`, `code_id`, `consume_token`, `consume_until`, `budget_mark`';

    public function __construct(private PDO $pdo)
    {
        Connection::requireExceptionMode($pdo);
    }

    /**
     * Inserts a new `open` flow holding the scope's live slot and returns its id (the `FlowId`).
     *
     * Raises the original duplicate-key `PDOException` when the scope already has a live flow; the engine
     * decides what that means (it never relies on this for its own flow control, which runs under the scope lock).
     */
    public function insertOpen(int $scopeId, DateTimeImmutable $createdAt, DateTimeImmutable $expiresAt, int $maxAttempts): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO `' . Tables::LEDGER . '` (`scope_id`, `state`, `active_slot`, `created_at`, `expires_at`, `max_attempts`) '
            . 'VALUES (:scope_id, :state, 1, :created_at, :expires_at, :max_attempts)',
        );
        $statement->execute([
            'scope_id' => $scopeId,
            'state' => FlowStateEnum::Open->value,
            'created_at' => Timestamp::toStorage($createdAt),
            'expires_at' => Timestamp::toStorage($expiresAt),
            'max_attempts' => $maxAttempts,
        ]);

        return Connection::insertedId($this->pdo);
    }

    public function find(int $flowId): ?FlowRowDTO
    {
        return $this->fetchOne('WHERE `id` = :id', ['id' => $flowId]);
    }

    /** Reads and locks one flow row (`FOR UPDATE`). */
    public function findForUpdate(int $flowId): ?FlowRowDTO
    {
        return $this->fetchOne('WHERE `id` = :id FOR UPDATE', ['id' => $flowId]);
    }

    /**
     * The flow the scope points at as its newest (`latest_flow_id`), in any state; `null` when the scope does not
     * exist, never had a flow, or that flow's row was deleted. The pointer is written with every new flow under the
     * scope lock and is left alone by deletions, so an older row that outlived the newest is never returned, which
     * ordering the remaining rows could not tell. One statement, so the pointer and the row come from one snapshot.
     * Plain read; takes no lock.
     */
    public function findLatest(ActorKey $actor, VerificationPurpose $purpose): ?FlowRowDTO
    {
        return $this->fetchOne(
            'WHERE `id` = (SELECT `latest_flow_id` FROM `' . Tables::SCOPES . '` '
            . 'WHERE `actor_type` = :actor_type AND `actor_id` = :actor_id AND `purpose` = :purpose)',
            ['actor_type' => $actor->type->value, 'actor_id' => $actor->id, 'purpose' => $purpose->value],
        );
    }

    /**
     * The scope's live flows (`open`, `active`, `consuming`), oldest first. At most one exists in this contract
     * version; the list shape is the contract's.
     *
     * @return list<FlowRowDTO>
     */
    public function findLive(int $scopeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `' . Tables::LEDGER . '` '
            . 'WHERE `scope_id` = :scope_id AND `active_slot` IS NOT NULL ORDER BY `id` ASC',
        );
        $statement->execute(['scope_id' => $scopeId]);

        $flows = [];
        foreach (Column::rows($statement->fetchAll(PDO::FETCH_ASSOC)) as $row) {
            $flows[] = $this->hydrate($row);
        }

        return $flows;
    }

    /**
     * `open` to `active`: records the issued code and keeps the slot. Succeeds only for a flow still `open`.
     */
    public function activate(int $flowId, int $codeId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `code_id` = :code_id '
            . 'WHERE `id` = :id AND `state` = :from_state',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::Active->value,
            'code_id' => $codeId,
            'id' => $flowId,
            'from_state' => FlowStateEnum::Open->value,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * The counterpart of {@see self::activate()} for a flow prepared without a code: the same conditional update by
     * the same key, which leaves the flow `open` with no code link. It changes no value, so it reports nothing (the
     * server counts changed rows); the caller holds the row's lock and has read it `open`.
     */
    public function keepOpen(int $flowId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `code_id` = :code_id '
            . 'WHERE `id` = :id AND `state` = :from_state',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::Open->value,
            'code_id' => null,
            'id' => $flowId,
            'from_state' => FlowStateEnum::Open->value,
        ]);
    }

    /**
     * Ends a live, non-reserved flow: moves it from `open` or `active` to a terminal state, releasing the slot
     * and stamping the end time in one statement. Succeeds only if the flow is still in one of `$from`.
     *
     * @param list<FlowStateEnum> $from `open` and/or `active`; a reserved (`consuming`) flow is not ended here.
     *
     * @throws VerificationInternalException When `$to` is not terminal or `$from` is empty or holds a non-ending state.
     */
    public function end(int $flowId, array $from, FlowStateEnum $to, DateTimeImmutable $endedAt): bool
    {
        if ($to->isLive() || $to === FlowStateEnum::ConsumeUnconfirmed) {
            throw new VerificationInternalException('A live flow can only be ended into a terminal state reachable without a reservation.');
        }

        if ($from === []) {
            throw new VerificationInternalException('At least one source state is required.');
        }

        $conditions = [];
        $bindings = ['to_state' => $to->value, 'ended_at' => Timestamp::toStorage($endedAt), 'id' => $flowId];

        foreach ($from as $index => $state) {
            if ($state !== FlowStateEnum::Open && $state !== FlowStateEnum::Active) {
                throw new VerificationInternalException('Only open or active flows are ended without a reservation.');
            }

            $conditions[] = ':from_' . $index;
            $bindings['from_' . $index] = $state->value;
        }

        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `active_slot` = NULL, `ended_at` = :ended_at '
            . 'WHERE `id` = :id AND `state` IN (' . implode(', ', $conditions) . ')',
        );
        $statement->execute($bindings);

        return $statement->rowCount() === 1;
    }

    /**
     * The scope's live flows like {@see self::findLive()}, but locking each row with `FOR UPDATE SKIP LOCKED`: a
     * row another transaction holds (a consumer's pending reservation) is left out instead of waited for. The
     * caller holds the scope lock.
     *
     * @return list<FlowRowDTO>
     */
    public function lockLiveSkipLocked(int $scopeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `' . Tables::LEDGER . '` '
            . 'WHERE `scope_id` = :scope_id AND `active_slot` IS NOT NULL ORDER BY `id` ASC FOR UPDATE SKIP LOCKED',
        );
        $statement->execute(['scope_id' => $scopeId]);

        $flows = [];
        foreach (Column::rows($statement->fetchAll(PDO::FETCH_ASSOC)) as $row) {
            $flows[] = $this->hydrate($row);
        }

        return $flows;
    }

    /**
     * `active` to `consuming`: reserves the flow's consumption under a token until `$until`, recording the scope's
     * `failure_total` as the budget mark. The flow keeps its slot and its stored code. Succeeds only for a flow
     * still `active`. The caller holds the scope lock.
     */
    public function reserve(int $flowId, #[SensitiveParameter] string $token, DateTimeImmutable $until, int $budgetMark): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `consume_token` = :token, `consume_until` = :until, '
            . '`budget_mark` = :mark WHERE `id` = :id AND `state` = :from_state',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::Consuming->value,
            'token' => $token,
            'until' => Timestamp::toStorage($until),
            'mark' => $budgetMark,
            'id' => $flowId,
            'from_state' => FlowStateEnum::Active->value,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * `consuming` to `consumed` inside the consumer's transaction: frees the slot and stamps the end time, only
     * while the flow is still `consuming` under this token, the reservation has not ended and the flow has not
     * expired. Touches this one row; the budget mark stays for the pending budget reset.
     */
    public function finalize(int $flowId, #[SensitiveParameter] string $token, DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `active_slot` = NULL, `ended_at` = :ended_at, '
            . '`consume_token` = NULL, `consume_until` = NULL '
            . 'WHERE `id` = :id AND `state` = :from_state AND `consume_token` = :token '
            . 'AND `consume_until` > :now_a AND `expires_at` > :now_b',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::Consumed->value,
            'ended_at' => Timestamp::toStorage($now),
            'id' => $flowId,
            'from_state' => FlowStateEnum::Consuming->value,
            'token' => $token,
            'now_a' => Timestamp::toStorage($now),
            'now_b' => Timestamp::toStorage($now),
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Locks one flow row without waiting (`FOR UPDATE SKIP LOCKED`): `null` when the row does not exist or
     * another transaction holds it, which the caller reads as "not now".
     */
    public function findForUpdateSkipLocked(int $flowId): ?FlowRowDTO
    {
        return $this->fetchOne('WHERE `id` = :id FOR UPDATE SKIP LOCKED', ['id' => $flowId]);
    }

    /**
     * `consuming` back to `active` after a confirmed rollback: the flow keeps its slot and code, and loses the
     * reservation proof and mark. Only while the flow is still `consuming` under this token, the reservation has
     * not ended and the flow has not expired.
     */
    public function restore(int $flowId, #[SensitiveParameter] string $token, DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `consume_token` = NULL, `consume_until` = NULL, '
            . '`budget_mark` = NULL WHERE `id` = :id AND `state` = :from_state AND `consume_token` = :token '
            . 'AND `consume_until` > :now_a AND `expires_at` > :now_b',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::Active->value,
            'id' => $flowId,
            'from_state' => FlowStateEnum::Consuming->value,
            'token' => $token,
            'now_a' => Timestamp::toStorage($now),
            'now_b' => Timestamp::toStorage($now),
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Ends the scope's reservations whose time is over (`consuming` to `consume_unconfirmed`, slot freed),
     * locking each with `FOR UPDATE SKIP LOCKED`: a reservation a consumer holds is left alone, never waited for.
     * A plain read decides first whether any reservation is over, so the common call takes no row lock. The caller
     * holds the scope lock.
     *
     * @return int The reservations ended.
     */
    public function endDueReservations(int $scopeId, DateTimeImmutable $now): int
    {
        $due = false;

        foreach ($this->findLive($scopeId) as $flow) {
            $due = $due || ($flow->state === FlowStateEnum::Consuming && $flow->consumeUntil !== null && $flow->consumeUntil <= $now);
        }

        if (!$due) {
            return 0;
        }

        $ended = 0;

        foreach ($this->lockLiveSkipLocked($scopeId) as $flow) {
            if ($flow->state === FlowStateEnum::Consuming && $flow->consumeUntil !== null && $flow->consumeUntil <= $now && $this->markUnconfirmed($flow->id, $now)) {
                ++$ended;
            }
        }

        return $ended;
    }

    /**
     * The highest budget mark among the scope's `consumed` flows, or `null` when none carries one: the pending
     * budget reset a successful reserved consumption leaves for the next write under the scope lock.
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function highestConsumedMark(int $scopeId): ?int
    {
        $statement = $this->pdo->prepare(
            'SELECT MAX(`budget_mark`) FROM `' . Tables::LEDGER . '` WHERE `scope_id` = :scope_id AND `state` = :consumed',
        );
        $statement->execute(['scope_id' => $scopeId, 'consumed' => FlowStateEnum::Consumed->value]);
        $mark = $statement->fetchColumn();

        if ($mark === false || $mark === null) {
            return null;
        }

        return Column::exactInt($mark) ?? throw new VerificationInternalException('The ledger returned an unexpected mark.');
    }

    /**
     * The actor and purpose a flow belongs to, as a plain read, or `null` when the flow or its scope is gone.
     *
     * @return array{string, string, string}|null Actor type, actor id, purpose.
     */
    public function ownerOf(int $flowId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT s.`actor_type`, s.`actor_id`, s.`purpose` FROM `' . Tables::LEDGER . '` l JOIN `' . Tables::SCOPES . '` s ON s.`id` = l.`scope_id` WHERE l.`id` = :id',
        );
        $statement->execute(['id' => $flowId]);
        $row = Column::row($statement->fetch(PDO::FETCH_ASSOC));

        return $row === null ? null : [Column::string($row, 'actor_type'), Column::string($row, 'actor_id'), Column::string($row, 'purpose')];
    }

    /**
     * Invalidates a live flow of any live state, `consuming` included: the flow becomes `invalidated`, releases
     * the slot, is stamped ended and loses any reservation proof. Succeeds only while the flow is still live,
     * so an ended flow is never touched.
     */
    public function invalidate(int $flowId, DateTimeImmutable $endedAt): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `active_slot` = NULL, `ended_at` = :ended_at, '
            . '`consume_token` = NULL, `consume_until` = NULL '
            . 'WHERE `id` = :id AND `state` IN (:open, :active, :consuming)',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::Invalidated->value,
            'ended_at' => Timestamp::toStorage($endedAt),
            'id' => $flowId,
            'open' => FlowStateEnum::Open->value,
            'active' => FlowStateEnum::Active->value,
            'consuming' => FlowStateEnum::Consuming->value,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Erases the flows of one scope whose id is above `$afterId`, at most `$limit` candidates, together with their
     * stored codes, skipping rows another transaction has locked (`FOR UPDATE SKIP LOCKED`) and deleting by
     * primary key only. The caller holds the scope lock.
     *
     * The caller pages forward with the returned highest candidate id, so a page whose rows are all deferred
     * (a code row locked elsewhere) cannot hide eligible rows behind it.
     *
     * @return array{int, int, int} The flows deleted, the highest candidate id read (`$afterId` when none) and
     *                              the number of candidates read; fewer than `$limit` means the scope has no
     *                              candidate above that id.
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function eraseBatch(int $scopeId, int $afterId, int $limit): array
    {
        $select = $this->pdo->prepare(
            'SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `scope_id` = :scope_id AND `id` > :after_id ORDER BY `id` ASC LIMIT ' . $limit
            . ' FOR UPDATE SKIP LOCKED',
        );
        $select->execute(['scope_id' => $scopeId, 'after_id' => $afterId]);

        $flowIds = [];

        foreach ($select->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $flowIds[] = Column::exactInt($id) ?? throw new VerificationInternalException('The ledger returned an unexpected id.');
        }

        return [$this->deleteWithCodes($flowIds)[0], $flowIds === [] ? $afterId : max($flowIds), count($flowIds)];
    }

    /**
     * Deletes the given flows, which the caller holds locked, after their stored codes, all by primary key.
     *
     * The code rows are locked with `FOR UPDATE SKIP LOCKED` first. A flow whose code row another transaction
     * holds is deferred whole (neither its code nor its ledger entry is deleted), so no half-erased pair is
     * left and nothing waits.
     *
     * @param list<int> $flowIds
     *
     * @return array{int, int} The number of flows and the number of stored codes deleted.
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function deleteWithCodes(array $flowIds): array
    {
        if ($flowIds === []) {
            return [0, 0];
        }

        $marks = implode(', ', array_fill(0, count($flowIds), '?'));

        $existing = $this->pdo->prepare('SELECT `flow_id` FROM `' . Tables::CODES . '` WHERE `flow_id` IN (' . $marks . ')');
        $existing->execute($flowIds);
        $withCode = [];

        foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $flowId) {
            $withCode[] = Column::exactInt($flowId) ?? throw new VerificationInternalException('The codes table returned an unexpected flow id.');
        }

        $locked = $this->pdo->prepare('SELECT `id`, `flow_id` FROM `' . Tables::CODES . '` WHERE `flow_id` IN (' . $marks . ') FOR UPDATE SKIP LOCKED');
        $locked->execute($flowIds);
        $codeIds = [];
        $lockedFlows = [];

        foreach ($locked->fetchAll(PDO::FETCH_NUM) as $row) {
            $pair = is_array($row) ? $row : throw new VerificationInternalException('The codes table returned a row of an unexpected shape.');
            $codeId = $pair[0] ?? null;
            $flowId = $pair[1] ?? null;
            $codeIds[] = Column::exactInt($codeId) ?? throw new VerificationInternalException('The codes table returned an unexpected id.');
            $lockedFlows[] = Column::exactInt($flowId) ?? throw new VerificationInternalException('The codes table returned an unexpected flow id.');
        }

        $deferred = array_diff($withCode, $lockedFlows);
        $flowIds = array_values(array_diff($flowIds, $deferred));

        if ($flowIds === []) {
            return [0, 0];
        }

        $codesDeleted = 0;

        foreach ($codeIds as $codeId) {
            $delete = $this->pdo->prepare('DELETE FROM `' . Tables::CODES . '` WHERE `id` = ?');
            $delete->execute([$codeId]);
            $codesDeleted += $delete->rowCount();
        }

        $marks = implode(', ', array_fill(0, count($flowIds), '?'));
        $deleted = $this->pdo->prepare('DELETE FROM `' . Tables::LEDGER . '` WHERE `id` IN (' . $marks . ')');
        $deleted->execute($flowIds);

        return [$deleted->rowCount(), $codesDeleted];
    }

    /**
     * The scopes that hold a live flow whose time is up: an `open` or `active` flow past its expiry, or a
     * `consuming` flow past its reservation end. Plain read, in scope order, only scopes after `$afterScopeId` so
     * that a caller pages forward past scopes it could not touch.
     *
     * @return list<int>
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function scopesWithDueFlows(DateTimeImmutable $now, int $afterScopeId, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT `scope_id` FROM `' . Tables::LEDGER . '` WHERE '
            . '`scope_id` > :after AND ((`state` IN (:open, :active) AND `expires_at` <= :now_a) OR (`state` = :consuming AND `consume_until` <= :now_b)) '
            . 'ORDER BY `scope_id` ASC LIMIT ' . $limit,
        );
        $statement->execute([
            'open' => FlowStateEnum::Open->value,
            'active' => FlowStateEnum::Active->value,
            'consuming' => FlowStateEnum::Consuming->value,
            'after' => $afterScopeId,
            'now_a' => Timestamp::toStorage($now),
            'now_b' => Timestamp::toStorage($now),
        ]);

        $ids = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = Column::exactInt($id) ?? throw new VerificationInternalException('The ledger returned an unexpected id.');
        }

        return $ids;
    }

    /**
     * A reserved flow whose reservation ended: `consuming` becomes `consume_unconfirmed`, releasing the slot. It
     * succeeds only while the flow is still `consuming` and its reservation is over.
     */
    public function markUnconfirmed(int $flowId, DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `active_slot` = NULL, `ended_at` = :ended_at, '
            . '`consume_token` = NULL, `consume_until` = NULL '
            . 'WHERE `id` = :id AND `state` = :consuming AND `consume_until` <= :now',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::ConsumeUnconfirmed->value,
            'ended_at' => Timestamp::toStorage($now),
            'id' => $flowId,
            'consuming' => FlowStateEnum::Consuming->value,
            'now' => Timestamp::toStorage($now),
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Up to `$limit` ended flows old enough to delete: terminal, created before `$createdBefore`, and (for `consumed`)
     * with no pending budget reset left, that is a `budget_mark` that is `NULL` or already at or below the scope's
     * `failure_base`. Only ids after `$afterId` are taken, so that a caller pages forward past candidates it had to
     * defer.
     *
     * Plain read, made before the transaction that deletes them, so that it does not open that transaction's snapshot
     * ({@see self::lockEnded()}). An answer stays true: an ended flow never changes again, and `failure_base` never
     * decreases.
     *
     * @return list<int>
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function purgeCandidates(DateTimeImmutable $createdBefore, int $afterId, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT l.`id` FROM `' . Tables::LEDGER . '` l WHERE l.`id` > :after AND l.`active_slot` IS NULL AND l.`created_at` < :created_before '
            . 'AND (l.`state` <> :consumed OR l.`budget_mark` IS NULL OR l.`budget_mark` <= '
            . '(SELECT s.`failure_base` FROM `' . Tables::SCOPES . '` s WHERE s.`id` = l.`scope_id`)) '
            . 'ORDER BY l.`id` ASC LIMIT ' . $limit,
        );
        $statement->execute([
            'after' => $afterId,
            'created_before' => Timestamp::toStorage($createdBefore),
            'consumed' => FlowStateEnum::Consumed->value,
        ]);

        $ids = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = Column::exactInt($id) ?? throw new VerificationInternalException('The ledger returned an unexpected id.');
        }

        return $ids;
    }

    /**
     * Locks those of the given flows that still exist and are ended, skipping rows another transaction holds. Locks only
     * ledger rows, and reads nothing plainly first: with `innodb_snapshot_isolation` on, the server refuses to lock a
     * row that changed after the transaction's snapshot was opened.
     *
     * @param list<int> $flowIds
     *
     * @return list<int>
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function lockEnded(array $flowIds): array
    {
        if ($flowIds === []) {
            return [];
        }

        $statement = $this->pdo->prepare(
            'SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` IN (' . implode(', ', array_fill(0, count($flowIds), '?')) . ') '
            . 'AND `active_slot` IS NULL ORDER BY `id` ASC FOR UPDATE SKIP LOCKED',
        );
        $statement->execute($flowIds);

        $ids = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = Column::exactInt($id) ?? throw new VerificationInternalException('The ledger returned an unexpected id.');
        }

        return $ids;
    }

    /**
     * How many ledger rows the scope still has, in any state; the plain read of a caller holding the scope lock.
     *
     * @throws VerificationInternalException When the database returns a value of an unexpected shape.
     */
    public function countFor(int $scopeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM `' . Tables::LEDGER . '` WHERE `scope_id` = :scope_id');
        $statement->execute(['scope_id' => $scopeId]);
        $count = $statement->fetchColumn();

        return Column::exactInt($count) ?? throw new VerificationInternalException('The ledger returned an unexpected count.');
    }

    /**
     * The scope's ledger entries created after `$since` (all of them when it is `null`), oldest first, in any state: the input of the cooldown
     * ladder and the floor.
     *
     * @return list<LedgerEntryDTO>
     */
    public function entriesSince(int $scopeId, ?DateTimeImmutable $since): array
    {
        $statement = $this->pdo->prepare(
            'SELECT `id`, `created_at`, `state` FROM `' . Tables::LEDGER . '` '
            . 'WHERE `scope_id` = :scope_id ' . ($since === null ? '' : 'AND `created_at` > :since ') . 'ORDER BY `id` ASC',
        );
        $statement->execute($since === null ? ['scope_id' => $scopeId] : ['scope_id' => $scopeId, 'since' => Timestamp::toStorage($since)]);

        $entries = [];

        foreach (Column::rows($statement->fetchAll(PDO::FETCH_ASSOC)) as $row) {
            $entries[] = new LedgerEntryDTO(
                Column::int($row, 'id'),
                Column::time($row, 'created_at'),
                Column::enum($row, 'state', FlowStateEnum::class),
            );
        }

        return $entries;
    }

    /**
     * The creation instants of the ledger entries of one actor and purpose, oldest first (ties by id), after `$since`
     * when given. The issuance throttle reads its windows from this; it runs on this repository's connection, so it
     * sees the transaction the caller is in.
     *
     * @return list<DateTimeImmutable>
     */
    public function issuanceTimes(ActorType $actorType, string $actorId, VerificationPurpose $purpose, ?DateTimeImmutable $since): array
    {
        $statement = $this->pdo->prepare(
            'SELECT l.`created_at` FROM `' . Tables::LEDGER . '` l '
            . 'JOIN `' . Tables::SCOPES . '` s ON s.`id` = l.`scope_id` '
            . 'WHERE s.`actor_type` = :actor_type AND s.`actor_id` = :actor_id AND s.`purpose` = :purpose '
            . ($since === null ? '' : 'AND l.`created_at` > :since ')
            . 'ORDER BY l.`created_at` ASC, l.`id` ASC',
        );
        $parameters = [
            'actor_type' => $actorType->value,
            'actor_id' => $actorId,
            'purpose' => $purpose->value,
        ];

        if ($since !== null) {
            $parameters['since'] = Timestamp::toStorage($since);
        }

        $statement->execute($parameters);

        $created = [];

        foreach (Column::rows($statement->fetchAll(PDO::FETCH_ASSOC)) as $row) {
            $created[] = Column::time($row, 'created_at');
        }

        return $created;
    }

    /**
     * Charges one attempt to an `open` or `active` flow that still has attempts left; returns whether it was
     * charged. A flow without a code yet is charged like one with a wrong code (design 3.7).
     */
    public function chargeAttempt(int $flowId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `flow_attempts` = `flow_attempts` + 1 '
            . 'WHERE `id` = :id AND `state` IN (:open, :active) AND `flow_attempts` < `max_attempts`',
        );
        $statement->execute(['id' => $flowId, 'open' => FlowStateEnum::Open->value, 'active' => FlowStateEnum::Active->value]);

        return $statement->rowCount() === 1;
    }

    /**
     * `active` back to `open` after an immediate consumption under an eligibility-neutral policy: the code is used
     * up and the attempt that used it is counted, in one update. The flow keeps its slot and loses the code link, so
     * it is in the state of a flow prepared without a code: no code is accepted for it, and the stored row, which
     * stays, refuses any further preparation. Succeeds only for a flow still `active` with an attempt left.
     */
    public function spendCode(int $flowId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE `' . Tables::LEDGER . '` SET `state` = :to_state, `code_id` = :code_id, `flow_attempts` = `flow_attempts` + 1 '
            . 'WHERE `id` = :id AND `state` = :from_state AND `flow_attempts` < `max_attempts`',
        );
        $statement->execute([
            'to_state' => FlowStateEnum::Open->value,
            'code_id' => null,
            'id' => $flowId,
            'from_state' => FlowStateEnum::Active->value,
        ]);

        return $statement->rowCount() === 1;
    }

    /** @param array<string, int|string> $bindings */
    private function fetchOne(string $where, array $bindings): ?FlowRowDTO
    {
        $statement = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM `' . Tables::LEDGER . '` ' . $where);
        $statement->execute($bindings);
        $row = Column::row($statement->fetch(PDO::FETCH_ASSOC));

        return $row === null ? null : $this->hydrate($row);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(#[SensitiveParameter] array $row): FlowRowDTO
    {
        return new FlowRowDTO(
            Column::int($row, 'id'),
            Column::int($row, 'scope_id'),
            Column::enum($row, 'state', FlowStateEnum::class),
            Column::nullableInt($row, 'active_slot'),
            Column::time($row, 'created_at'),
            Column::time($row, 'expires_at'),
            Column::nullableTime($row, 'ended_at'),
            Column::int($row, 'flow_attempts'),
            Column::int($row, 'max_attempts'),
            Column::nullableInt($row, 'code_id'),
            Column::nullableString($row, 'consume_token'),
            Column::nullableTime($row, 'consume_until'),
            Column::nullableInt($row, 'budget_mark'),
        );
    }
}
