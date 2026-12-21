<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle;
use Maatify\Verification\Adapter\Redis\RedisReadCache;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;
use Maatify\Verification\Tests\Support\Policies;

/** Builders the Redis tests share: a registry, the complete empty history, and the two adapters. */
final class Fixtures
{
    private function __construct() {}

    /** @return array{complete: bool, retired: list<array{prefix: string, purposes: list<string>, maxTtlSeconds: int}>} */
    public static function complete(): array
    {
        return ['complete' => true, 'retired' => []];
    }

    /** @param array<int, int>|null $limits */
    public static function registry(?array $limits = null): VerificationPolicyRegistry
    {
        return new VerificationPolicyRegistry([Policies::email(limits: $limits), Policies::reset($limits)]);
    }

    /** @param array<mixed>|null $history */
    public static function cache(ScriptClientInterface|RespClient $client, string $prefix, ?array $history = null, ?VerificationPolicyRegistry $policies = null): RedisReadCache
    {
        return new RedisReadCache(self::script($client), $policies ?? self::registry(), $prefix, $history ?? self::complete());
    }

    /** @param array<mixed>|null $history */
    public static function throttle(ScriptClientInterface|RespClient $client, string $prefix, ?VerificationPolicyRegistry $policies = null, ?array $history = null): RedisIssuanceThrottle
    {
        return new RedisIssuanceThrottle(self::script($client), $policies ?? self::registry(), $prefix, $history ?? self::complete());
    }

    private static function script(ScriptClientInterface|RespClient $client): ScriptClientInterface
    {
        return $client instanceof RespClient ? new RespScriptClient($client) : $client;
    }
}
