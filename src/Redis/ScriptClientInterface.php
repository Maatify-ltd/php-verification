<?php

declare(strict_types=1);

namespace Maatify\Verification\Redis;

/**
 * The only operation the Redis adapters need from a Redis client: run one Lua script atomically.
 *
 * An implementation is a thin transport bridge. It normalizes the reply (nil to `null`, integer to `int`, string to
 * `string`, a multi-bulk to a `list` by the same rule) and raises an exception for every failed command: a
 * connection problem, a timeout or an error reply of the server. It does not judge what a reply means, and it never
 * re-runs a script (a script that changes state may already have run when a call ends ambiguously).
 */
interface ScriptClientInterface
{
    /**
     * @param string $script The Lua source.
     * @param list<string> $keys The `KEYS` of the script.
     * @param list<string|int> $arguments The `ARGV` of the script.
     *
     * @return int|string|list<mixed>|null The normalized reply.
     *
     * @throws \Throwable On any failure of the command.
     */
    public function eval(string $script, array $keys, array $arguments): int|string|array|null;
}
