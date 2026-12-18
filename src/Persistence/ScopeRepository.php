<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use DateTimeImmutable;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\VerificationPurpose;
use PDO;
use RuntimeException;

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

    public function __construct(private PDO $pdo)
    {
        Connection::requireExceptionMode($pdo);
    }

    /** Plain read; takes no lock. */
    public function find(ActorKey $actor, VerificationPurpose $purpose): ?ScopeRow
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
     * Creates the scope row if it does not exist, then locks it (`SELECT ... FOR UPDATE`) and returns it.
     *
     * Creation is idempotent and race-safe: two connections inserting the same scope end with one row and the
     * same id: a connection blocked on the creating transaction resumes with the existing id after its commit, or
     * inserts its own row after its rollback. The statement never uses `INSERT IGNORE`, so a rejected value still
     * raises instead of vanishing.
     *
     * @throws RuntimeException When the row is gone between the upsert and the lock (a purge in between); the
     *                          engine re-runs the whole call in that case.
     */
    public function lock(ActorKey $actor, VerificationPurpose $purpose, DateTimeImmutable $now): ScopeRow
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
            ?? throw new RuntimeException('The scope row vanished between creation and locking.');
    }

    /**
     * Points the scope at its newest flow (ordering and diagnosis only). Returns whether the row **changed**: it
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

    /** @param array<mixed>|null $row */
    private function hydrate(?array $row): ?ScopeRow
    {
        if ($row === null) {
            return null;
        }

        return new ScopeRow(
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
