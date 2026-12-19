<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use Maatify\Verification\Redis\ScriptClientInterface;

/**
 * The test double of a client bridge over {@see RespClient} (no PHP extension needed): it runs one script as one
 * command, so the tests can count commands. The shipped bridges are proven on their real clients separately.
 */
final readonly class RespScriptClient implements ScriptClientInterface
{
    public function __construct(public RespClient $client) {}

    public function eval(string $script, array $keys, array $arguments): int|string|array|null
    {
        $reply = $this->client->command('EVAL', $script, count($keys), ...$keys, ...$arguments);

        if (is_array($reply)) {
            return array_values($reply);
        }

        return is_int($reply) || is_string($reply) ? $reply : null;
    }
}
