<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

use PDO;
use PDOStatement;

/** A connection that counts the statements sent through it, so a test can prove the order of reads. */
final class CountingPdo extends PDO
{
    public int $statements = 0;

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->statements;

        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        ++$this->statements;

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        ++$this->statements;

        return parent::exec($statement);
    }
}
