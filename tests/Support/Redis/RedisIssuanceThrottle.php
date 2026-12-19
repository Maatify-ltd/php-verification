<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Contract\ErasableIssuanceThrottleInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;
use Throwable;

/**
 * The reference Redis implementation of the issuance throttle contract (design D10, D17). One Lua script decides
 * and consumes in a single step, so two concurrent calls cannot both pass if either exhausts the limit; an allowed
 * call is recorded and never refunded; and a backend that cannot answer fails closed with a
 * {@see VerificationInfrastructureException}. It applies the same `window => allowed` limits of the policy as the
 * built-in throttle, counted over a sliding window of its own entries.
 *
 * It is weaker than the ledger-backed default in one known way: Redis memory is volatile, so a restart or an
 * eviction forgets the counts. The cooldown ladder, the floor and the guess budget stay in the database either way.
 */
final readonly class RedisIssuanceThrottle implements ErasableIssuanceThrottleInterface
{
    private const string CONSUME = <<<'LUA'
        local now = tonumber(ARGV[1])
        local widest = tonumber(ARGV[2])
        local pairs_count = tonumber(ARGV[3])
        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - widest)
        local retry = 0
        for i = 0, pairs_count - 1 do
            local window = tonumber(ARGV[4 + i * 2])
            local allowed = tonumber(ARGV[5 + i * 2])
            local inside = redis.call('ZRANGEBYSCORE', KEYS[1], '(' .. (now - window), '+inf')
            if #inside >= allowed then
                local oldest = tonumber(redis.call('ZSCORE', KEYS[1], inside[#inside - allowed + 1]))
                local wait = oldest + window - now
                if wait > retry then
                    retry = wait
                end
            end
        end
        if retry > 0 then
            return retry
        end
        redis.call('ZADD', KEYS[1], now, ARGV[4 + pairs_count * 2])
        redis.call('PEXPIRE', KEYS[1], widest)
        redis.call('SADD', KEYS[2], ARGV[5 + pairs_count * 2])
        redis.call('PEXPIRE', KEYS[2], widest)
        return 0
        LUA;

    private const string ERASE = <<<'LUA'
        local purposes = redis.call('SMEMBERS', KEYS[1])
        for _, purpose in ipairs(purposes) do
            redis.call('DEL', ARGV[1] .. purpose)
        end
        redis.call('DEL', KEYS[1])
        return 1
        LUA;

    public function __construct(
        private RespClient $client,
        private ClockInterface $clock,
        private VerificationPolicyRegistry $policies,
        private string $prefix,
    ) {}

    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
    {
        $policy = $this->policies->get($actorType, $purpose);
        $actor = new ActorKey($actorType, $actorId);
        $now = $this->clock->now();
        $nowMs = $now->getTimestamp() * 1000 + (int) $now->format('v');
        /** @var list<int> $arguments */
        $arguments = [];

        foreach ($policy->issuanceLimits as $window => $allowed) {
            $arguments[] = $window * 1000;
            $arguments[] = $allowed;
        }

        $command = [
            'EVAL',
            self::CONSUME,
            2,
            $this->key($actor, $purpose),
            $this->indexKey($actor),
            $nowMs,
            max(0, ...array_keys($policy->issuanceLimits)) * 1000,
            count($policy->issuanceLimits),
            ...$arguments,
            bin2hex(random_bytes(8)),
            $purpose->value,
        ];

        try {
            $retryMs = $this->client->command(...$command);
        } catch (Throwable $exception) {
            throw new VerificationInfrastructureException('The issuance throttle backend cannot answer.', previous: $exception);
        }

        if (!is_int($retryMs)) {
            throw new VerificationInfrastructureException('The issuance throttle backend returned an unexpected answer.');
        }

        if ($retryMs > 0) {
            throw new VerificationRateLimitedException(max(1, (int) ceil($retryMs / 1000)));
        }
    }

    public function eraseActor(ActorType $actorType, string $actorId): void
    {
        $actor = new ActorKey($actorType, $actorId);

        try {
            $this->client->command('EVAL', self::ERASE, 1, $this->indexKey($actor), $this->prefix . 't:' . $actor->canonical() . ':');
        } catch (Throwable $exception) {
            throw new VerificationInfrastructureException('The issuance throttle backend could not erase the actor.', previous: $exception);
        }
    }

    private function key(ActorKey $actor, VerificationPurpose $purpose): string
    {
        return $this->prefix . 't:' . $actor->canonical() . ':' . $purpose->value;
    }

    private function indexKey(ActorKey $actor): string
    {
        return $this->prefix . 'ti:' . $actor->canonical();
    }
}
