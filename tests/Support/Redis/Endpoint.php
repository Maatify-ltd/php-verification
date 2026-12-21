<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use Maatify\Verification\Adapter\Redis\Client\PhpRedisScriptClient;
use Maatify\Verification\Adapter\Redis\Client\PredisScriptClient;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;
use Predis\Client;
use RuntimeException;

/**
 * The disposable Redis the Integration suite starts (never a consumer's), and a client of each kind connected to
 * it. Every test that changes server settings or flushes goes through here, so the guard below is the single place
 * that refuses a non-disposable endpoint.
 */
final class Endpoint
{
    private function __construct() {}

    public static function host(): string
    {
        return RespClient::endpoint()[0];
    }

    public static function port(): int
    {
        return RespClient::endpoint()[1];
    }

    /** The disposable endpoint only: loopback, and proven by this run's marker before any command but the proof. */
    public static function resp(): RespClient
    {
        return RespClient::fromEnvironment();
    }

    public static function phpRedis(float $timeout = 2.0, float $readTimeout = 2.0): \Redis
    {
        if (!extension_loaded('redis')) {
            throw new RuntimeException('The Redis integration tests need ext-redis (the phpredis bridge is proven on the real client).');
        }

        self::resp();
        $redis = new \Redis();
        $redis->connect(self::host(), self::port(), $timeout, null, 0, $readTimeout);

        return $redis;
    }

    public static function predis(float $timeout = 2.0, float $readWriteTimeout = 2.0): Client
    {
        self::resp();

        return new Client(['host' => self::host(), 'port' => self::port(), 'timeout' => $timeout, 'read_write_timeout' => $readWriteTimeout]);
    }

    /** @return array<string, ScriptClientInterface> One entry per client kind, all on the disposable instance. */
    public static function clients(): array
    {
        return [
            'resp' => new RespScriptClient(self::resp()),
            'phpredis' => new PhpRedisScriptClient(self::phpRedis()),
            'predis' => new PredisScriptClient(self::predis()),
        ];
    }
}
