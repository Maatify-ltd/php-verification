<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Repository\Pdo;

use DateTimeImmutable;
use Maatify\Verification\Repository\Pdo\Timestamp;

/**
 * The `WHERE` of one search and its parameters. Every value gets a placeholder of its own, so the statement also
 * prepares on the server, which refuses a name used twice. Only trusted SQL text is added; values are bound.
 *
 * @internal
 */
final class SqlConditions
{
    /** @var list<string> */
    private array $conditions = [];

    /** @var array<string, string|int> */
    private array $params = [];

    public function __construct(private readonly string $prefix = 'p') {}

    /** Stores the value and returns the placeholder that stands for it, colon included. */
    public function bind(string|int $value): string
    {
        $name = $this->prefix . count($this->params);
        $this->params[$name] = $value;

        return ':' . $name;
    }

    public function add(string $condition): void
    {
        $this->conditions[] = $condition;
    }

    /** `$column` within `[from, until)`; a missing bound does not restrict. */
    public function window(string $column, ?DateTimeImmutable $from, ?DateTimeImmutable $until): void
    {
        if ($from !== null) {
            $this->add($column . ' >= ' . $this->bind(Timestamp::toStorage($from)));
        }

        if ($until !== null) {
            $this->add($column . ' < ' . $this->bind(Timestamp::toStorage($until)));
        }
    }

    public function where(): string
    {
        return $this->conditions === [] ? '' : ' WHERE ' . implode(' AND ', $this->conditions);
    }

    /** @return array<string, string|int> */
    public function params(): array
    {
        return $this->params;
    }
}
