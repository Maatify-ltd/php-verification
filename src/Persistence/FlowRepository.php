<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use DateTimeImmutable;
use LogicException;
use Maatify\Verification\Enum\FlowState;
use PDO;
use RuntimeException;

/**
 * Named SQL over the issuance ledger (one row per flow).
 *
 * Every transition is a conditional `UPDATE` whose `WHERE` names the state it moves from, so a stale caller
 * changes nothing and learns that from the `false` return; the database CHECK constraints then guarantee that
 * the state, the live slot and the end time move together. Reservation transitions (`consuming`) belong to the
 * transactional-consume stage and are deliberately absent here. Storage failures propagate as the original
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
            'state' => FlowState::Open->value,
            'created_at' => Timestamp::toStorage($createdAt),
            'expires_at' => Timestamp::toStorage($expiresAt),
            'max_attempts' => $maxAttempts,
        ]);

        return Connection::insertedId($this->pdo);
    }

    public function find(int $flowId): ?FlowRow
    {
        return $this->fetchOne('WHERE `id` = :id', ['id' => $flowId]);
    }

    /** Reads and locks one flow row (`FOR UPDATE`). */
    public function findForUpdate(int $flowId): ?FlowRow
    {
        return $this->fetchOne('WHERE `id` = :id FOR UPDATE', ['id' => $flowId]);
    }

    /**
     * The scope's live flows (`open`, `active`, `consuming`), oldest first. At most one exists in this contract
     * version; the list shape is the contract's.
     *
     * @return list<FlowRow>
     */
    public function findLive(int $scopeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `' . Tables::LEDGER . '` '
            . 'WHERE `scope_id` = :scope_id AND `active_slot` IS NOT NULL ORDER BY `id` ASC',
        );
        $statement->execute(['scope_id' => $scopeId]);

        $flows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $flows[] = is_array($row) ? $this->hydrate($row) : throw new RuntimeException('The ledger returned a row of an unexpected shape.');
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
            'to_state' => FlowState::Active->value,
            'code_id' => $codeId,
            'id' => $flowId,
            'from_state' => FlowState::Open->value,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Ends a live, non-reserved flow: moves it from `open` or `active` to a terminal state, releasing the slot
     * and stamping the end time in one statement. Succeeds only if the flow is still in one of `$from`.
     *
     * @param list<FlowState> $from `open` and/or `active`; a reserved (`consuming`) flow is not ended here.
     *
     * @throws LogicException When `$to` is not terminal or `$from` is empty or holds a non-ending state.
     */
    public function end(int $flowId, array $from, FlowState $to, DateTimeImmutable $endedAt): bool
    {
        if ($to->isLive() || $to === FlowState::ConsumeUnconfirmed) {
            throw new LogicException('A live flow can only be ended into a terminal state reachable without a reservation.');
        }

        if ($from === []) {
            throw new LogicException('At least one source state is required.');
        }

        $conditions = [];
        $bindings = ['to_state' => $to->value, 'ended_at' => Timestamp::toStorage($endedAt), 'id' => $flowId];

        foreach ($from as $index => $state) {
            if ($state !== FlowState::Open && $state !== FlowState::Active) {
                throw new LogicException('Only open or active flows are ended without a reservation.');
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
     * The scope's ledger entries created after `$since`, oldest first, in any state: the input of the cooldown
     * ladder and the floor.
     *
     * @return list<LedgerEntry>
     */
    public function entriesSince(int $scopeId, DateTimeImmutable $since): array
    {
        $statement = $this->pdo->prepare(
            'SELECT `id`, `created_at`, `state` FROM `' . Tables::LEDGER . '` '
            . 'WHERE `scope_id` = :scope_id AND `created_at` > :since ORDER BY `id` ASC',
        );
        $statement->execute(['scope_id' => $scopeId, 'since' => Timestamp::toStorage($since)]);

        $entries = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('The ledger returned a row of an unexpected shape.');
            }

            $entries[] = new LedgerEntry(
                Column::int($row, 'id'),
                Column::time($row, 'created_at'),
                FlowState::from(Column::string($row, 'state')),
            );
        }

        return $entries;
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
        $statement->execute(['id' => $flowId, 'open' => FlowState::Open->value, 'active' => FlowState::Active->value]);

        return $statement->rowCount() === 1;
    }

    /** @param array<string, int|string> $bindings */
    private function fetchOne(string $where, array $bindings): ?FlowRow
    {
        $statement = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM `' . Tables::LEDGER . '` ' . $where);
        $statement->execute($bindings);
        $row = Column::row($statement->fetch(PDO::FETCH_ASSOC));

        return $row === null ? null : $this->hydrate($row);
    }

    /** @param array<mixed> $row */
    private function hydrate(array $row): FlowRow
    {
        return new FlowRow(
            Column::int($row, 'id'),
            Column::int($row, 'scope_id'),
            FlowState::from(Column::string($row, 'state')),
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
