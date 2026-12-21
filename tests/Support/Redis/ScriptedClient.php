<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use Maatify\Verification\Adapter\Redis\ScriptClientInterface;
use Throwable;

/**
 * A client that answers from a queue and records every call, so a test can feed an adapter exactly the reply it is
 * checking (including the ones a real server never sends) and prove how many scripts it ran.
 */
final class ScriptedClient implements ScriptClientInterface
{
    /** @var list<array{script: string, keys: list<string>, arguments: list<string|int>}> */
    public array $calls = [];

    /** @param list<int|string|list<mixed>|null|Throwable> $replies */
    public function __construct(private array $replies = []) {}

    public function eval(string $script, array $keys, array $arguments): int|string|array|null
    {
        $this->calls[] = ['script' => $script, 'keys' => $keys, 'arguments' => $arguments];
        $reply = array_shift($this->replies);

        if ($reply instanceof Throwable) {
            throw $reply;
        }

        return $reply;
    }
}
