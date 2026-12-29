<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Redis;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Contract\ErasableIssuanceThrottleInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * The Redis implementation of the issuance throttle contract. One Lua script decides and consumes in a single step, so
 * two concurrent calls cannot both pass if either exhausts the limit; an allowed call is recorded and never refunded;
 * and a backend that cannot answer, or answers anything but a documented reply, fails closed with a
 * {@see VerificationInfrastructureException}. It applies the `window => allowed` limits of the policy, counted over a
 * sliding window of its own entries.
 *
 * Time: the Redis server's own clock (`TIME`, read inside the script) is the only time authority of this adapter, for
 * the stored score and for every key expiry, whatever the application's clock says. The application's `ClockInterface`
 * stays the source for everything the engine itself decides.
 *
 * Identical policies: every writer to one throttle namespace (one prefix) must be built from the same issuance limits.
 * Each call prunes counts older than the widest window of the calling registry, so a writer with a shorter window
 * deletes counts that a longer-window writer still needs, and the history declaration does not prevent that (it only
 * governs erasure). A change of limits is a coordinated transition to a new prefix; counts are not carried over, and a
 * window that is lengthened starts under-counting until it refills.
 *
 * It is weaker than the ledger-backed default in one known way: Redis memory is volatile, so a restart, an eviction or
 * a rollback of the server's history forgets or reverts counts. Use a dedicated instance with `noeviction` and
 * persistence suited to it; the cooldown ladder, the floor and the guess budget stay in the database either way. Every
 * key has a lifetime; the purposes index never expires before any key it points to.
 */
final readonly class RedisIssuanceThrottle implements ErasableIssuanceThrottleInterface
{
    /** The widest issuance window the adapter accepts, in seconds (see {@see ErasureScope::MAX_BOUND_SECONDS}). */
    public const int MAX_WINDOW_SECONDS = ErasureScope::MAX_BOUND_SECONDS;

    /** The most issuances one window may allow: each is a member of a sorted set. */
    public const int MAX_ALLOWED = 1_000_000;

    /**
     * Replies: `0` allowed, a positive integer the wait in milliseconds. A wrong-typed key is refused before the first
     * write: a Lua script is isolated, not rolled back, so an error after a write would leave a count (or a key
     * without a lifetime) behind.
     */
    private const string CONSUME = <<<'LUA'
        if redis.call('TYPE', KEYS[1])['ok'] ~= 'none' and redis.call('TYPE', KEYS[1])['ok'] ~= 'zset' then
            return redis.error_reply('WRONGTYPE the throttle key holds another type')
        end
        if redis.call('TYPE', KEYS[2])['ok'] ~= 'none' and redis.call('TYPE', KEYS[2])['ok'] ~= 'set' then
            return redis.error_reply('WRONGTYPE the throttle index holds another type')
        end
        local time = redis.call('TIME')
        local now = tonumber(time[1]) * 1000 + math.floor(tonumber(time[2]) / 1000)
        local widest = tonumber(ARGV[1])
        local pairs_count = tonumber(ARGV[2])
        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - widest)
        local retry = 0
        for i = 0, pairs_count - 1 do
            local window = tonumber(ARGV[3 + i * 2])
            local allowed = tonumber(ARGV[4 + i * 2])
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
        redis.call('ZADD', KEYS[1], now, ARGV[3 + pairs_count * 2])
        redis.call('PEXPIRE', KEYS[1], widest)
        redis.call('SADD', KEYS[2], ARGV[4 + pairs_count * 2])
        if redis.call('PTTL', KEYS[2]) < widest then
            redis.call('PEXPIRE', KEYS[2], widest)
        end
        return 0
        LUA;

    /** Where this adapter may have written, for the erasure. */
    private ErasureScope $history;

    /**
     * @param VerificationPolicyRegistry $policies The policies whose issuance limits apply; the same for every writer
     *     to the prefix.
     * @param string $prefix The non-empty start of every key; not shared with another component or application.
     * @param array<mixed> $history The mandatory declaration of where this deployment ever wrote under the adapter:
     *     `array{complete: bool, retired: list<array{prefix: string, purposes: list<string>, maxTtlSeconds: int}>}`.
     *     Each `retired` entry is an earlier prefix with the purposes written under it and the longest lifetime, in
     *     seconds, a key could carry there. `complete` attests that every key is under the current prefix and purposes
     *     or under a `retired` entry; while it is `false` an erasure deletes what it knows and is still reported as
     *     failed.
     *
     * @throws InvalidValueException When the prefix is empty, the history declaration is missing a part or malformed,
     *     or a policy of the registry has an issuance window above {@see self::MAX_WINDOW_SECONDS} or a limit above
     *     {@see self::MAX_ALLOWED} (the core policy accepts them; this adapter cannot represent them exactly).
     */
    public function __construct(
        private ScriptClientInterface $client,
        private VerificationPolicyRegistry $policies,
        private string $prefix,
        array $history,
    ) {
        if ($prefix === '') {
            throw new InvalidValueException('The Redis key prefix must not be empty.');
        }

        foreach ($policies->all() as $policy) {
            foreach ($policy->issuanceLimits as $window => $allowed) {
                if ($window < 1 || $window > self::MAX_WINDOW_SECONDS || $allowed < 1 || $allowed > self::MAX_ALLOWED) {
                    throw new InvalidValueException('An issuance limit of the Redis throttle needs a window of 1 to ' . self::MAX_WINDOW_SECONDS . ' seconds and 1 to ' . self::MAX_ALLOWED . ' allowed.');
                }
            }
        }

        $this->history = ErasureScope::fromArray($history);
    }

    /**
     * Consumes one issuance if every window of the policy has room, in one atomic script.
     *
     * @throws VerificationRateLimitedException When a window is full; nothing is consumed.
     * @throws \Maatify\Verification\Exception\PolicyNotRegisteredException When no policy is registered for the pair.
     * @throws VerificationInfrastructureException When Redis cannot answer or answers anything but a documented reply.
     *     The attempt may have been counted all the same; it is not refunded.
     */
    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
    {
        $policy = $this->policies->get($actorType, $purpose);
        $actor = new ActorKey($actorType, $actorId);
        /** @var list<int> $arguments */
        $arguments = [];

        foreach ($policy->issuanceLimits as $window => $allowed) {
            $arguments[] = $window * 1000;
            $arguments[] = $allowed;
        }

        // A client that cannot run the command raises a VerificationInfrastructureException (the ScriptClientInterface
        // contract), which reaches the caller as it is, so the throttle fails closed; nothing else is converted.
        $retryMs = $this->client->eval(
            self::CONSUME,
            [$this->key($actor, $purpose), $this->indexKey($actor)],
            [
                max(0, ...array_keys($policy->issuanceLimits)) * 1000,
                count($policy->issuanceLimits),
                ...$arguments,
                bin2hex(random_bytes(8)),
                $purpose->value,
            ],
        );

        if (!is_int($retryMs) || $retryMs < 0) {
            throw VerificationInfrastructureException::permanent('The issuance throttle backend returned an unexpected answer.');
        }

        if ($retryMs > 0) {
            throw new VerificationRateLimitedException(max(1, (int) ceil($retryMs / 1000)));
        }
    }

    /**
     * Deletes everything counted for the actor, under the current prefix and the declared history.
     *
     * @throws VerificationInfrastructureException When Redis cannot answer, a key was left or had a lifetime outside
     *     the declared bounds, or the history is not attested complete. Keys may have been deleted all the same; it is
     *     safe to repeat.
     */
    public function eraseActor(ActorType $actorType, string $actorId): void
    {
        $actor = new ActorKey($actorType, $actorId);
        $widest = 1;

        foreach ($this->policies->all() as $policy) {
            if ($policy->actorType->value === $actorType->value) {
                $widest = max($widest, ...array_keys($policy->issuanceLimits));
            }
        }

        $this->history->erase(
            $this->client,
            $actor,
            $this->prefix,
            'ti:',
            't:',
            '',
            ErasureScope::registryPurposes($this->policies, $actor),
            $widest,
        );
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
