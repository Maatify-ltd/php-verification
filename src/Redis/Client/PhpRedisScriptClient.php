<?php

declare(strict_types=1);

namespace Maatify\Verification\Redis\Client;

use LogicException;
use Maatify\Verification\Redis\ScriptClientInterface;
use RuntimeException;

/**
 * The bridge from the `ext-redis` client (phpredis) to {@see ScriptClientInterface}: transport normalization only.
 * Nothing of the client library is loaded until an instance exists, and an instance needs the client object itself.
 *
 * The consumer owns the connection: AUTH, TLS, the database, reconnection and closing. The bridge refuses at
 * construction what the client reports reliably as unsafe for the adapters: a client-side key prefix (the scripts
 * derive keys inside, so a prefix would split them), a serializer or compression, and unlimited (non-positive)
 * connect or read timeouts. A script that changes state may already have run when a call ends ambiguously and must
 * never run twice: the integration tests prove that this client, with its default retry option, does not re-run it
 * (design 3.2 ب), so the option is not refused. What the client does not report stays a documented precondition.
 */
final readonly class PhpRedisScriptClient implements ScriptClientInterface
{
    /**
     * @throws LogicException When the client is not connected or is configured in a way the adapters cannot use.
     */
    public function __construct(private \Redis $redis)
    {
        if (!$redis->isConnected()) {
            throw new LogicException('The Redis client must be connected before it is given to the adapters.');
        }

        $prefix = self::option($redis, \Redis::OPT_PREFIX);

        if (is_string($prefix) && $prefix !== '') {
            throw new LogicException('A client-side key prefix is not supported: pass the prefix to the adapter instead.');
        }

        if (self::option($redis, \Redis::OPT_SERIALIZER) !== \Redis::SERIALIZER_NONE || self::option($redis, \Redis::OPT_COMPRESSION) !== \Redis::COMPRESSION_NONE) {
            throw new LogicException('A serializer or compression on the client is not supported.');
        }

        $connect = $redis->getTimeout();
        $read = $redis->getReadTimeout();

        if ($connect <= 0.0 || $read <= 0.0) {
            throw new LogicException('Set positive connect and read timeouts on the client.');
        }
    }

    /** The client's reported option, typed as what it is on the wire (the client libraries' own stubs differ by version). */
    private static function option(\Redis $redis, int $option): mixed
    {
        return $redis->getOption($option);
    }

    public function eval(string $script, array $keys, array $arguments): int|string|array|null
    {
        $this->redis->clearLastError();
        $reply = $this->redis->eval($script, [...$keys, ...array_map(strval(...), $arguments)], count($keys));

        if ($reply === false && $this->redis->getLastError() !== null) {
            $this->redis->clearLastError();

            throw new RuntimeException('The Redis server rejected the script.');
        }

        return self::normalize($reply);
    }

    /** @return int|string|list<mixed>|null */
    private static function normalize(mixed $reply): int|string|array|null
    {
        if ($reply === false || $reply === null) {
            return null;
        }

        if (is_int($reply) || is_string($reply)) {
            return $reply;
        }

        if (is_array($reply) && array_is_list($reply)) {
            return array_map(self::normalize(...), $reply);
        }

        throw new RuntimeException('The Redis client returned a reply of an unsupported type.');
    }
}
