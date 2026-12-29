<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Redis;

use Maatify\Verification\Exception\InvalidIdentifierException;
use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use stdClass;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * The Redis implementation of {@see VerificationReadCacheInterface}. Each operation that touches the generation is ONE
 * Lua script, so Redis runs it without interleaving: the compare-and-set of `put` cannot be split by an invalidation.
 * Single node only: the scripts derive keys inside, so it is not Redis Cluster safe.
 *
 * Keys: `g:<actor>` the generation (a random value; its absence is a generation nobody holds), `e:<actor>:<purpose>`
 * an entry, `p:<actor>` the purposes that have an entry, all under the consumer's `prefix`. An entry carries the
 * generation it was stored under and `get` serves it only while that generation is current, so an entry never outlives
 * its generation. Every key has a lifetime: an entry at most {@see self::MAX_ENTRY_SECONDS}, the generation and the
 * index {@see self::KEY_SECONDS}.
 *
 * Replies are validated here: a miss is `null`, a refused compare-and-set is `false`, and anything the script should
 * not return is a {@see VerificationInfrastructureException}, which the engine logs and survives. `invalidateActor`
 * removes the actor's keys of the declared history (see {@see ErasureScope}) and fails unless that history is attested
 * complete, so an incomplete erasure is never reported as done.
 */
final readonly class RedisReadCache implements VerificationReadCacheInterface
{
    /** The longest entry lifetime accepted. */
    public const int MAX_ENTRY_SECONDS = 3600;

    /**
     * The lifetime of the generation and the purposes index. A stored `put` renews both; `beginRead` renews the
     * generation.
     */
    public const int KEY_SECONDS = 86400;

    /** KEYS: generation, entry. Replies with both values, or nil when either is missing. */
    private const string FETCH = <<<'LUA'
        local generation = redis.call('GET', KEYS[1])
        if not generation then
            return false
        end
        local raw = redis.call('GET', KEYS[2])
        if not raw then
            return false
        end
        return {generation, raw}
        LUA;

    /**
     * KEYS: generation. ARGV: a new random generation, stored only when there is none. Replies with the current one.
     * The lifetime in the script is {@see self::KEY_SECONDS}.
     */
    private const string BEGIN = <<<'LUA'
        local g = redis.call('GET', KEYS[1])
        if not g then
            g = ARGV[1]
            redis.call('SET', KEYS[1], g)
        end
        redis.call('EXPIRE', KEYS[1], 86400)
        return g
        LUA;

    /**
     * KEYS: generation, entry, purposes index. ARGV: the token's generation, the encoded view, its lifetime in
     * seconds, the purpose. Replies `1` when stored and `0` when the generation moved. A wrong-typed index is refused
     * before the first write, because a script is not rolled back. The lifetimes in the script are
     * {@see self::KEY_SECONDS}.
     */
    private const string PUT = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then
            return 0
        end
        if redis.call('TYPE', KEYS[3])['ok'] ~= 'none' and redis.call('TYPE', KEYS[3])['ok'] ~= 'set' then
            return redis.error_reply('WRONGTYPE the purposes index holds another type')
        end
        redis.call('SET', KEYS[2], ARGV[2], 'EX', tonumber(ARGV[3]))
        redis.call('SADD', KEYS[3], ARGV[4])
        redis.call('EXPIRE', KEYS[3], 86400)
        redis.call('EXPIRE', KEYS[1], 86400)
        return 1
        LUA;

    private const string CORRUPT = 'The Redis cache returned a corrupt entry.';

    /** Where this adapter may have written, for the erasure. */
    private ErasureScope $history;

    /**
     * @param VerificationPolicyRegistry $policies Names the purposes an erasure covers.
     * @param string $prefix The non-empty start of every key; not shared with another component or application.
     * @param array<mixed> $history The mandatory declaration of where this deployment ever wrote under the adapter:
     *     `array{complete: bool, retired: list<array{prefix: string, purposes: list<string>, maxTtlSeconds: int}>}`.
     *     Each `retired` entry is an earlier prefix with the purposes written under it and the longest lifetime, in
     *     seconds, a key could carry there. `complete` attests that every key is under the current prefix and purposes
     *     or under a `retired` entry; while it is `false` an erasure deletes what it knows and is still reported as
     *     failed.
     *
     * @throws InvalidValueException When the prefix is empty or the history declaration is missing a part or
     *     malformed.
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

        $this->history = ErasureScope::fromArray($history);
    }

    /**
     * The actor's generation, created now when there is none.
     *
     * @throws VerificationInfrastructureException When Redis cannot answer or returns no generation.
     */
    public function beginRead(ActorKey $actor): ReadToken
    {
        $generation = $this->run(self::BEGIN, [$this->generationKey($actor)], [bin2hex(random_bytes(12))]);

        if (!is_string($generation) || $generation === '') {
            throw VerificationInfrastructureException::permanent('The Redis cache returned no generation.');
        }

        return new ReadToken($actor, $generation);
    }

    /**
     * The cached view, or `null` on a miss; an entry stored under another generation is a miss.
     *
     * @throws VerificationInfrastructureException When Redis cannot answer, or the entry is not exactly what this
     *     class stores.
     */
    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        $reply = $this->run(self::FETCH, [$this->generationKey($actor), $this->entryKey($actor, $purpose)], []);

        if ($reply === null) {
            return null;
        }

        if (!is_array($reply) || count($reply) !== 2 || !is_string($reply[0]) || !is_string($reply[1])) {
            throw VerificationInfrastructureException::permanent('The Redis cache returned an unexpected entry.');
        }

        return self::decode($reply[1], $reply[0]);
    }

    /**
     * Stores the view only while the actor's generation is still the token's, in one atomic script.
     *
     * @return bool `true` when stored; `false` when the generation moved, or when the lifetime is not 1 to
     *     {@see self::MAX_ENTRY_SECONDS} seconds.
     *
     * @throws VerificationInfrastructureException When Redis cannot answer or answers anything but a documented reply.
     */
    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_ENTRY_SECONDS) {
            return false;
        }

        $reply = $this->run(
            self::PUT,
            [$this->generationKey($token->actor), $this->entryKey($token->actor, $purpose), $this->purposesKey($token->actor)],
            [$token->generation, self::encode($token->generation, $view), $ttlSeconds, $purpose->value],
        );

        return match ($reply) {
            1 => true,
            0 => false,
            default => throw VerificationInfrastructureException::permanent('The Redis cache returned an unexpected answer to a store.'),
        };
    }

    /**
     * Deletes the generation and every entry of the actor, under the current prefix and the declared history.
     *
     * @throws VerificationInfrastructureException When Redis cannot answer, a key was left or had a lifetime outside
     *     the declared bounds, or the history is not attested complete. Keys may have been deleted all the same; it is
     *     safe to repeat.
     */
    public function invalidateActor(ActorKey $actor): void
    {
        $this->history->erase(
            $this->client,
            $actor,
            $this->prefix,
            'p:',
            'e:',
            'g:',
            ErasureScope::registryPurposes($this->policies, $actor),
            self::KEY_SECONDS,
        );
    }

    /**
     * @param list<string> $keys
     * @param list<string|int> $arguments
     *
     * @return int|string|list<mixed>|null
     */
    private function run(string $script, array $keys, array $arguments): int|string|array|null
    {
        // A client that cannot run the command raises a VerificationInfrastructureException (the ScriptClientInterface
        // contract); nothing else is converted.
        return $this->client->eval($script, $keys, $arguments);
    }

    private function generationKey(ActorKey $actor): string
    {
        return $this->prefix . 'g:' . $actor->canonical();
    }

    private function purposesKey(ActorKey $actor): string
    {
        return $this->prefix . 'p:' . $actor->canonical();
    }

    private function entryKey(ActorKey $actor, VerificationPurpose $purpose): string
    {
        return $this->prefix . 'e:' . $actor->canonical() . ':' . $purpose->value;
    }

    /**
     * The stored form of a view, the only one {@see self::decode()} accepts. The generation is stored inside, so an
     * entry tells which one it belongs to.
     */
    private static function encode(string $generation, FlowViewDTO $view): string
    {
        $utc = new DateTimeZone('UTC');

        return json_encode([
            'g' => $generation,
            'l' => array_map(
                static fn(LiveFlowDTO $flow): array => [$flow->flowId->value, $flow->expiresAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u'), $flow->flowAttemptsRemaining],
                $view->liveFlows,
            ),
            'x' => $view->exhausted,
            'n' => $view->nextStartAllowedAt?->setTimezone($utc)->format('Y-m-d\TH:i:s.u'),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The whole stored schema, strictly: a JSON object with exactly the keys `g` (non-empty string), `l` (a JSON
     * array of `[flow id, UTC time, attempts]` arrays), `x` (bool) and `n` (null or UTC time), every time in the
     * exact format `encode` writes (so an invalid calendar date that a parser would normalize is refused). The JSON
     * is decoded to objects, so a JSON object is never taken for an array: `{}` is not the empty list `[]`, and a
     * row or a list written as an object with numeric keys is refused. A valid entry of another generation is a miss
     * (`null`, decided after the payload is validated); anything that is not exactly what `encode` writes is corrupt.
     */
    private static function decode(string $raw, string $generation): ?FlowViewDTO
    {
        try {
            $object = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw VerificationInfrastructureException::permanent(self::CORRUPT, previous: $exception);
        }

        $data = $object instanceof stdClass ? get_object_vars($object) : null;

        if (
            $data === null
            || array_keys($data) !== ['g', 'l', 'x', 'n']
            || !is_string($data['g']) || $data['g'] === ''
            || !is_array($data['l']) || !array_is_list($data['l'])
            || !is_bool($data['x'])
            || !($data['n'] === null || is_string($data['n']))
        ) {
            throw VerificationInfrastructureException::permanent(self::CORRUPT);
        }

        // The whole payload was validated above, so only now does a different generation mean an ordinary miss: a
        // corrupt entry is an infrastructure failure whatever generation it carries.
        $stale = $data['g'] !== $generation;

        try {
            $flows = [];

            foreach ($data['l'] as $row) {
                if (!is_array($row) || !array_is_list($row) || count($row) !== 3 || !is_int($row[0]) || !is_string($row[1]) || !is_int($row[2])) {
                    throw VerificationInfrastructureException::permanent(self::CORRUPT);
                }

                $flows[] = new LiveFlowDTO(new FlowId($row[0]), self::time($row[1]), $row[2]);
            }

            $view = new FlowViewDTO($flows, $data['x'], $data['n'] === null ? null : self::time($data['n']));

            return $stale ? null : $view;
        } catch (InvalidValueException|InvalidIdentifierException $exception) {
            throw VerificationInfrastructureException::permanent(self::CORRUPT, previous: $exception);
        }
    }

    /**
     * A UTC time in exactly the format `encode` writes; a string that only parses after normalization is refused.
     * The shape is checked before parsing, so a text the parser itself rejects (a null byte raises a `ValueError`)
     * is reported as a corrupt entry like any other.
     */
    private static function time(string $text): DateTimeImmutable
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\z/', $text) !== 1) {
            throw VerificationInfrastructureException::permanent(self::CORRUPT);
        }

        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u', $text, new DateTimeZone('UTC'));

        if ($time === false || $time->format('Y-m-d\TH:i:s.u') !== $text) {
            throw VerificationInfrastructureException::permanent(self::CORRUPT);
        }

        return $time;
    }
}
