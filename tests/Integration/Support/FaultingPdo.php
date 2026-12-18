<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

use PDO;
use PDOException;

/**
 * A connection that loses the answer to one chosen `COMMIT`, to witness an unknown commit outcome.
 *
 * With `$commitFirst` the server really commits and the answer is then lost (the database kept the work, the
 * caller sees a failure); without it the commit never reaches the server (the work is rolled back). Which
 * `COMMIT` fails is counted from 1 across the connection's lifetime.
 */
final class FaultingPdo extends PDO
{
    private int $commits = 0;

    private ?int $failOn = null;

    private bool $commitFirst = false;

    public function failCommit(int $number, bool $commitFirst): void
    {
        $this->commits = 0;
        $this->failOn = $number;
        $this->commitFirst = $commitFirst;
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

        return parent::exec($statement);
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

        throw new PDOException('Lost connection while committing.');
    }
}
