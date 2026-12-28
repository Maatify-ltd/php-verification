<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

use Closure;
use PDO;
use PDOStatement;

/**
 * A connection that lets a test act right before one chosen statement is sent, so that another session's commit lands
 * exactly between two statements of an operation, without a guessed delay.
 */
final class InterleavingPdo extends PDO
{
    /** @var list<string> */
    private array $fragments = [];

    /** @var null|Closure(): mixed */
    private ?Closure $action = null;

    private bool $everyTime = false;

    /** How many times the chosen statement was reached. */
    public int $reached = 0;

    /**
     * @param list<string> $fragments The statement is the first one prepared that contains all of them.
     * @param Closure(): mixed $action
     */
    public function before(array $fragments, Closure $action, bool $everyTime = false): void
    {
        $this->fragments = $fragments;
        $this->action = $action;
        $this->everyTime = $everyTime;
        $this->reached = 0;
    }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $action = $this->action;

        if ($action !== null && array_filter($this->fragments, static fn(string $fragment): bool => !str_contains($query, $fragment)) === []) {
            ++$this->reached;
            $this->action = null;
            $action();
            $this->action = $this->everyTime ? $action : null;
        }

        return parent::prepare($query, $options);
    }
}
