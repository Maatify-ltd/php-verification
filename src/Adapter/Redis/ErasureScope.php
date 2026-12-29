<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Redis;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\ActorKey;

/**
 * The operator's attestation of where an adapter may have written, and the one erasure script both adapters run.
 * `Erased` is reported only when the script verified an empty scope AND the history is attested complete; otherwise
 * the call fails, so a result never claims more than was established.
 *
 * @internal
 */
final readonly class ErasureScope
{
    /**
     * The largest lifetime, in seconds, an adapter key or a declared retired bound may carry: 31 days. The scripts
     * compare lifetimes in milliseconds as Lua numbers (doubles), exact far beyond this, and PHP multiplies in
     * integers, so no value accepted here can overflow or lose precision.
     */
    public const int MAX_BOUND_SECONDS = 2_678_400;

    /**
     * Deletes every key of one actor under every group (prefix, purposes), then verifies that nothing is left and
     * that every key found had a lifetime inside the group's bound (no lifetime, or a longer one, means the
     * attestation is inconsistent). ARGV: actor, index segment, entry segment, fixed segment (may be empty),
     * group count, then per group: prefix, bound in seconds, purpose count, purposes. Returns `1` or `0`.
     */
    private const string SCRIPT = <<<'LUA'
        local actor = ARGV[1]
        local indexSegment = ARGV[2]
        local entrySegment = ARGV[3]
        local fixedSegment = ARGV[4]
        local groups = tonumber(ARGV[5])
        local pos = 6
        local bad = 0
        local candidates = {}
        for _ = 1, groups do
            local prefix = ARGV[pos]
            local limit = tonumber(ARGV[pos + 1]) * 1000
            local count = tonumber(ARGV[pos + 2])
            pos = pos + 3
            local purposes = {}
            for i = 1, count do
                purposes[ARGV[pos]] = true
                pos = pos + 1
            end
            local indexKey = prefix .. indexSegment .. actor
            for _, purpose in ipairs(redis.call('SMEMBERS', indexKey)) do
                purposes[purpose] = true
            end
            candidates[#candidates + 1] = {indexKey, limit}
            if fixedSegment ~= '' then
                candidates[#candidates + 1] = {prefix .. fixedSegment .. actor, limit}
            end
            for purpose, _ in pairs(purposes) do
                candidates[#candidates + 1] = {prefix .. entrySegment .. actor .. ':' .. purpose, limit}
            end
        end
        for _, candidate in ipairs(candidates) do
            if redis.call('EXISTS', candidate[1]) == 1 then
                local ttl = redis.call('PTTL', candidate[1])
                if ttl < 0 or ttl > candidate[2] then
                    bad = 1
                end
            end
        end
        for _, candidate in ipairs(candidates) do
            redis.call('DEL', candidate[1])
        end
        for _, candidate in ipairs(candidates) do
            if redis.call('EXISTS', candidate[1]) == 1 then
                bad = 1
            end
        end
        if bad == 1 then
            return 0
        end
        return 1
        LUA;

    /** @param list<array{prefix: string, purposes: list<string>, maxTtlSeconds: int}> $retired */
    private function __construct(
        private bool $complete,
        private array $retired,
    ) {}

    /**
     * @param array<mixed> $history The mandatory declaration of where this deployment ever wrote under the adapter:
     *     `array{complete: bool, retired: list<array{prefix: string, purposes: list<string>, maxTtlSeconds: int}>}`.
     *     Each `retired` entry is an earlier prefix with the purposes written under it and the longest lifetime, in
     *     seconds, a key could carry there. `complete` attests that every key is under the current prefix and purposes
     *     or under a `retired` entry; while it is `false` an erasure deletes what it knows and is still reported as
     *     failed.
     *
     * @throws InvalidValueException When the declaration is missing a part or malformed.
     */
    public static function fromArray(array $history): self
    {
        if (array_keys($history) !== ['complete', 'retired'] && array_keys($history) !== ['retired', 'complete']) {
            throw new InvalidValueException('The history declaration must have exactly the keys "complete" and "retired".');
        }

        $retired = $history['retired'];

        if (!is_bool($history['complete']) || !is_array($retired) || !array_is_list($retired)) {
            throw new InvalidValueException('The history declaration needs a boolean "complete" and a list "retired".');
        }

        /** @var list<array{prefix: string, purposes: list<string>, maxTtlSeconds: int}> $entries */
        $entries = [];

        foreach ($retired as $entry) {
            if (
                !is_array($entry)
                || array_diff(array_keys($entry), ['prefix', 'purposes', 'maxTtlSeconds']) !== []
                || !is_string($entry['prefix'] ?? null) || $entry['prefix'] === ''
                || !is_array($entry['purposes'] ?? null) || !array_is_list($entry['purposes'])
                || !is_int($entry['maxTtlSeconds'] ?? null) || $entry['maxTtlSeconds'] < 1 || $entry['maxTtlSeconds'] > self::MAX_BOUND_SECONDS
            ) {
                throw new InvalidValueException('Each retired entry needs a non-empty prefix, a list of purposes and a maxTtlSeconds from 1 to ' . self::MAX_BOUND_SECONDS . '.');
            }

            $purposes = [];

            foreach ($entry['purposes'] as $purpose) {
                if (!is_string($purpose) || $purpose === '') {
                    throw new InvalidValueException('Each retired purpose must be a non-empty string.');
                }

                $purposes[] = $purpose;
            }

            $entries[] = ['prefix' => $entry['prefix'], 'purposes' => $purposes, 'maxTtlSeconds' => $entry['maxTtlSeconds']];
        }

        return new self($history['complete'], $entries);
    }

    /**
     * The purposes of the registry for one actor type.
     *
     * @return list<string>
     */
    public static function registryPurposes(VerificationPolicyRegistry $policies, ActorKey $actor): array
    {
        $purposes = [];

        foreach ($policies->all() as $policy) {
            if ($policy->actorType->value === $actor->type->value) {
                $purposes[] = $policy->purpose->value;
            }
        }

        return $purposes;
    }

    /**
     * Runs the erasure of one actor and fails unless the scope was verified empty and the history is complete.
     *
     * @param string $indexSegment Key segment of the purposes index (`p:` or `ti:`).
     * @param string $entrySegment Key segment of one purpose's data (`e:` or `t:`).
     * @param string $fixedSegment Key segment of a per-actor key without purpose (`g:`), or an empty string.
     * @param list<string> $currentPurposes The registry purposes of the actor type.
     * @param int $currentBoundSeconds The longest lifetime a key under the current prefix can carry.
     *
     * @throws VerificationInfrastructureException When anything remains, the declaration is inconsistent or
     *     incomplete, or the reply is not `1`.
     */
    public function erase(
        ScriptClientInterface $client,
        ActorKey $actor,
        string $currentPrefix,
        string $indexSegment,
        string $entrySegment,
        string $fixedSegment,
        array $currentPurposes,
        int $currentBoundSeconds,
    ): void {
        /** @var array<string, array{purposes: array<string, true>, bound: int}> $groups */
        $groups = [$currentPrefix => ['purposes' => array_fill_keys($currentPurposes, true), 'bound' => $currentBoundSeconds]];

        foreach ($this->retired as $entry) {
            $group = $groups[$entry['prefix']] ?? ['purposes' => [], 'bound' => 0];
            $groups[$entry['prefix']] = [
                'purposes' => $group['purposes'] + array_fill_keys($entry['purposes'], true),
                'bound' => max($group['bound'], $entry['maxTtlSeconds']),
            ];
        }

        $arguments = [$actor->canonical(), $indexSegment, $entrySegment, $fixedSegment, count($groups)];

        foreach ($groups as $prefix => $group) {
            $purposes = array_map('strval', array_keys($group['purposes']));
            array_push($arguments, $prefix, $group['bound'], count($purposes), ...$purposes);
        }

        $reply = $client->eval(self::SCRIPT, [], $arguments);

        if ($reply !== 1) {
            throw VerificationInfrastructureException::permanent('The Redis erasure could not verify an empty scope.');
        }

        if (!$this->complete) {
            throw VerificationInfrastructureException::permanent('The Redis key history is not attested complete, so the erasure is not complete.');
        }
    }
}
