<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Redis;

use Maatify\Verification\Exception\VerificationInfrastructureException;

/**
 * The only operation the Redis adapters need from a Redis client: run one Lua script atomically.
 *
 * An implementation is a thin transport bridge. It normalizes the reply (nil to `null`, integer to `int`, string to
 * `string`, a multi-bulk to a `list` by the same rule) and, for every failed command (a connection problem, a
 * timeout, an error reply of the server), raises a {@see VerificationInfrastructureException} that keeps the client's
 * own exception as its cause. It does not judge what a reply means, and it never re-runs a script (a script that
 * changes state may already have run when a call ends ambiguously). The adapters pass that exception on as it is
 * and convert nothing else, so a defect in a client (a `TypeError`, say) is never reported as an outage.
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
     * @throws VerificationInfrastructureException On any failure of the command; not retryable unless the bridge can
     *                                               prove the condition is transient.
     */
    public function eval(string $script, array $keys, array $arguments): int|string|array|null;
}
