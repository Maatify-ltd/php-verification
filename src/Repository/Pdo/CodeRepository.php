<?php

declare(strict_types=1);

namespace Maatify\Verification\Repository\Pdo;

use Maatify\Verification\DTO\CodeRowDTO;
use DateTimeImmutable;
use Maatify\Verification\Enum\CodeKindEnum;
use PDO;

/**
 * Named SQL over `maa_verification_codes`: the stored fingerprint, bound to one flow.
 *
 * Only fingerprints are stored; the raw code never reaches this class. Storage failures propagate as the
 * original `PDOException`; transactions belong to the caller.
 *
 * @internal
 */
final readonly class CodeRepository
{
    public function __construct(private PDO $pdo)
    {
        Connection::requireExceptionMode($pdo);
    }

    /**
     * Stores the preparation row of a flow and returns its id: the fingerprint of the issued code, or for a flow
     * prepared without a code a random value that belongs to no issued code. A second row for the same flow raises the
     * original duplicate-key `PDOException`.
     */
    public function insert(
        int $flowId,
        #[\SensitiveParameter]
        string $fingerprint,
        CodeKindEnum $kind,
        int $keyVersion,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO `' . Tables::CODES . '` (`flow_id`, `fingerprint`, `kind`, `key_version`, `created_at`, `expires_at`) '
            . 'VALUES (:flow_id, :fingerprint, :kind, :key_version, :created_at, :expires_at)',
        );
        $statement->bindValue(':flow_id', $flowId, PDO::PARAM_INT);
        $statement->bindValue(':fingerprint', $fingerprint, PDO::PARAM_LOB);
        $statement->bindValue(':kind', $kind->value);
        $statement->bindValue(':key_version', $keyVersion, PDO::PARAM_INT);
        $statement->bindValue(':created_at', Timestamp::toStorage($createdAt));
        $statement->bindValue(':expires_at', Timestamp::toStorage($expiresAt));
        $statement->execute();

        return Connection::insertedId($this->pdo);
    }

    /** The stored row of the flow, or `null` while the flow is not prepared. Plain read; takes no lock. */
    public function findByFlow(int $flowId): ?CodeRowDTO
    {
        $statement = $this->pdo->prepare(
            'SELECT `id`, `flow_id`, `fingerprint`, `kind`, `key_version`, `created_at`, `expires_at` '
            . 'FROM `' . Tables::CODES . '` WHERE `flow_id` = :flow_id',
        );
        $statement->execute(['flow_id' => $flowId]);
        $row = Column::row($statement->fetch(PDO::FETCH_ASSOC));

        if ($row === null) {
            return null;
        }

        return new CodeRowDTO(
            Column::int($row, 'id'),
            Column::int($row, 'flow_id'),
            Column::string($row, 'fingerprint'),
            Column::enum($row, 'kind', CodeKindEnum::class),
            Column::int($row, 'key_version'),
            Column::time($row, 'created_at'),
            Column::time($row, 'expires_at'),
        );
    }
}
