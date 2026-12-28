<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

use PDO;
use PDOException;
use PDOStatement;

/**
 * A connection that loses the answer to one chosen `COMMIT`, to witness an unknown commit outcome.
 *
 * With `$commitFirst` the server really commits and the answer is then lost (the database kept the work, the
 * caller sees a failure); without it the commit never reaches the server (the work is rolled back). Which
 * `COMMIT` fails is counted from 1 across the connection's lifetime. What is sent after that failure is counted too:
 * a transaction begun or a statement prepared or run, the end of the failed transaction itself excepted.
 */
final class FaultingPdo extends PDO
{
    private int $commits = 0;

    private ?int $failOn = null;

    private bool $commitFirst = false;

    private bool $lost = false;

    public int $usesAfterTheFailure = 0;

    public function failCommit(int $number, bool $commitFirst): void
    {
        $this->commits = 0;
        $this->failOn = $number;
        $this->lost = false;
        $this->usesAfterTheFailure = 0;
        $this->commitFirst = $commitFirst;
    }

    public function beginTransaction(): bool
    {
        $this->countUse();

        return parent::beginTransaction();
    }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->countUse();

        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->countUse();

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function commit(): bool
    {
        return $this->commitWith(fn(): bool => parent::commit());
    }

    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'COMMIT')) {
            $result = 0;
            $this->commitWith(function () use (&$result, $statement): bool {
                $result = parent::exec($statement);

                return true;
            });

            return $result;
        }

        $this->countUse();

        return parent::exec($statement);
    }

    private function countUse(): void
    {
        $this->usesAfterTheFailure += $this->lost ? 1 : 0;
    }

    /**
     * @param callable(): bool $really Performs the real commit.
     */
    private function commitWith(callable $really): bool
    {
        ++$this->commits;

        if ($this->failOn !== $this->commits) {
            return $really();
        }

        if ($this->commitFirst) {
            $really();
        }

        $this->lost = true;

        throw new PDOException('Lost connection while committing.');
    }
}
