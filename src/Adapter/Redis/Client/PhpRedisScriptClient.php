<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Redis\Client;

use Maatify\Verification\Exception\CapabilityUnavailableException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;

/**
 * The bridge from the `ext-redis` client (phpredis) to {@see ScriptClientInterface}: transport normalization only.
 * Nothing of the client library is loaded until an instance exists, and an instance needs the client object itself.
 *
 * The consumer owns the connection: AUTH, TLS, the database, reconnection and closing. The bridge refuses at
 * construction what the client reports reliably as unsafe for the adapters: a client-side key prefix (the scripts
 * derive keys inside, so a prefix would split them), a serializer or compression, and unlimited (non-positive) connect
 * or read timeouts. A script that changes state may already have run when a call ends ambiguously and must never run
 * twice: the integration tests prove that this client, with its default retry option, does not re-run it, so the
 * option is accepted within the tested range 0..{@see self::MAX_RETRIES} and refused beyond it. The configuration is
 * read once, at construction: changing the client's options while it is wired is outside what the bridge can see and
 * is not supported. What the client does not report stays a documented precondition.
 */
final readonly class PhpRedisScriptClient implements ScriptClientInterface
{
    /**
     * The largest `OPT_MAX_RETRIES` that the real-client fault test runs (an EVAL whose reply is lost is not run
     * again at 0, 1, the default 10 and this value). A larger value is refused rather than assumed.
     */
    public const int MAX_RETRIES = 100;

    private \Redis $redis;

    /**
     * @param object $redis A connected `\Redis` (phpredis).
     *
     * @throws CapabilityUnavailableException When `ext-redis` is not loaded (it is an optional prerequisite).
     * @throws InvalidValueException When the object is not a phpredis client, is not connected, or is configured in a
     *     way the adapters cannot use.
     */
    public function __construct(object $redis)
    {
        if (!extension_loaded('redis')) {
            throw new CapabilityUnavailableException('The phpredis bridge needs ext-redis, which is not loaded.');
        }

        if (!$redis instanceof \Redis) {
            throw new InvalidValueException('The phpredis bridge needs a \\Redis client.');
        }

        $this->redis = $redis;

        if (!$redis->isConnected()) {
            throw new InvalidValueException('The Redis client must be connected before it is given to the adapters.');
        }

        $prefix = self::option($redis, \Redis::OPT_PREFIX);

        if (is_string($prefix) && $prefix !== '') {
            throw new InvalidValueException('A client-side key prefix is not supported: pass the prefix to the adapter instead.');
        }

        if (self::option($redis, \Redis::OPT_SERIALIZER) !== \Redis::SERIALIZER_NONE || self::option($redis, \Redis::OPT_COMPRESSION) !== \Redis::COMPRESSION_NONE) {
            throw new InvalidValueException('A serializer or compression on the client is not supported.');
        }

        $retries = self::option($redis, \Redis::OPT_MAX_RETRIES);

        if (is_int($retries) && ($retries < 0 || $retries > self::MAX_RETRIES)) {
            throw new InvalidValueException('OPT_MAX_RETRIES outside 0..' . self::MAX_RETRIES . ' is not a tested setting.');
        }

        $connect = $redis->getTimeout();
        $read = $redis->getReadTimeout();

        if ($connect <= 0.0 || $read <= 0.0) {
            throw new InvalidValueException('Set positive connect and read timeouts on the client.');
        }
    }

    /** The client's reported option, typed as what it is on the wire (the client libraries' own stubs differ by version). */
    private static function option(\Redis $redis, int $option): mixed
    {
        return $redis->getOption($option);
    }

    /**
     * Runs the script once and normalizes the reply. phpredis reports nil as `false`, which becomes `null`, and a
     * status reply as `true`, which is refused like any other unsupported type.
     *
     * @throws VerificationInfrastructureException When the command failed, the server rejected the script, or the
     *     reply has an unsupported type; not retryable.
     */
    public function eval(string $script, array $keys, array $arguments): int|string|array|null
    {
        $this->redis->clearLastError();

        try {
            $reply = $this->redis->eval($script, [...$keys, ...array_map(strval(...), $arguments)], count($keys));
        } catch (\RedisException $exception) {
            throw VerificationInfrastructureException::permanent('The Redis command failed.', $exception);
        }

        if ($reply === false && $this->redis->getLastError() !== null) {
            $this->redis->clearLastError();

            throw VerificationInfrastructureException::permanent('The Redis server rejected the script.');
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

        throw VerificationInfrastructureException::permanent('The Redis client returned a reply of an unsupported type.');
    }
}
