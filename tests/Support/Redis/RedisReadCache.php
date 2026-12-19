<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Maatify\Verification\Contract\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Result\FlowView;
use Maatify\Verification\Result\LiveFlow;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\FlowId;
use Maatify\Verification\Value\VerificationPurpose;
use RuntimeException;

/**
 * The reference Redis implementation of {@see VerificationReadCacheInterface} (design D17). Each of the four
 * operations that touch the generation is ONE Lua script, so Redis runs it without interleaving: the
 * compare-and-set of `put` cannot be split by an invalidation. Single-node scripts (keys are derived inside the
 * script from one actor), so it is not Redis Cluster safe as written; a cluster adapter would hash-tag the actor.
 *
 * Keys: `g:<actor>` the generation (a random value; its absence is a generation nobody holds), `e:<actor>:<purpose>`
 * an entry, `p:<actor>` the purposes that have an entry. An invalidation deletes all of them, so it leaves nothing
 * keyed by the actor id behind. An entry carries the generation it was stored under, and `get` is one script that
 * serves it only while that generation is the one current right now, so an entry can never outlive its generation.
 *
 * Lifetimes: an accepted entry lives at most {@see self::MAX_ENTRY_SECONDS} (a longer one is refused, nothing is
 * stored), while the generation and the purposes index are renewed to 86400 seconds by every `put`; they therefore
 * outlive every entry, and an invalidation can always find what it must delete. The engine's own lifetime is capped
 * at 300 seconds, well inside the limit.
 */
final class RedisReadCache implements VerificationReadCacheInterface
{
    /** The longest entry lifetime accepted; the generation and the index are renewed to 86400 seconds on each put. */
    public const int MAX_ENTRY_SECONDS = 3600;

    private const string FETCH = <<<'LUA'
        local generation = redis.call('GET', KEYS[1])
        if not generation then
            return false
        end
        local raw = redis.call('GET', KEYS[2])
        if not raw then
            return false
        end
        local ok, decoded = pcall(cjson.decode, raw)
        if not ok or type(decoded) ~= 'table' or decoded['g'] ~= generation then
            return false
        end
        return raw
        LUA;

    private const string BEGIN = <<<'LUA'
        local g = redis.call('GET', KEYS[1])
        if not g then
            g = ARGV[1]
            redis.call('SET', KEYS[1], g)
        end
        redis.call('EXPIRE', KEYS[1], 86400)
        return g
        LUA;

    private const string PUT = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then
            return 0
        end
        redis.call('SET', KEYS[2], ARGV[2], 'EX', tonumber(ARGV[3]))
        redis.call('SADD', KEYS[3], ARGV[4])
        redis.call('EXPIRE', KEYS[3], 86400)
        redis.call('EXPIRE', KEYS[1], 86400)
        return 1
        LUA;

    private const string INVALIDATE = <<<'LUA'
        local purposes = redis.call('SMEMBERS', KEYS[2])
        for _, purpose in ipairs(purposes) do
            redis.call('DEL', ARGV[1] .. purpose)
        end
        redis.call('DEL', KEYS[2])
        redis.call('DEL', KEYS[1])
        return 1
        LUA;

    public function __construct(
        private readonly RespClient $client,
        private readonly string $prefix,
    ) {}

    public function beginRead(ActorKey $actor): ReadToken
    {
        $generation = $this->client->command('EVAL', self::BEGIN, 1, $this->generationKey($actor), bin2hex(random_bytes(12)));

        return new ReadToken($actor, is_string($generation) ? $generation : throw new RuntimeException('Redis returned no generation.'));
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowView
    {
        $raw = $this->client->command('EVAL', self::FETCH, 2, $this->generationKey($actor), $this->entryKey($actor, $purpose));

        return is_string($raw) ? self::decode($raw) : null;
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowView $view, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_ENTRY_SECONDS) {
            return false;
        }

        $stored = $this->client->command(
            'EVAL',
            self::PUT,
            3,
            $this->generationKey($token->actor),
            $this->entryKey($token->actor, $purpose),
            $this->purposesKey($token->actor),
            $token->generation,
            self::encode($token->generation, $view),
            $ttlSeconds,
            $purpose->value,
        );

        return $stored === 1;
    }

    public function invalidateActor(ActorKey $actor): void
    {
        $this->client->command(
            'EVAL',
            self::INVALIDATE,
            2,
            $this->generationKey($actor),
            $this->purposesKey($actor),
            $this->prefix . 'e:' . $actor->canonical() . ':',
        );
    }

    /** The generation an entry was stored under, or `null` when there is no entry; for the tests' invariant. */
    public function entryGeneration(ActorKey $actor, VerificationPurpose $purpose): ?string
    {
        $raw = $this->client->command('GET', $this->entryKey($actor, $purpose));

        if (!is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) && is_string($decoded['g'] ?? null) ? $decoded['g'] : null;
    }

    /** The current generation, or `null` when nobody holds one. */
    public function currentGeneration(ActorKey $actor): ?string
    {
        $value = $this->client->command('GET', $this->generationKey($actor));

        return is_string($value) ? $value : null;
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

    public static function encode(string $generation, FlowView $view): string
    {
        $utc = new DateTimeZone('UTC');

        return json_encode([
            'g' => $generation,
            'l' => array_map(
                static fn(LiveFlow $flow): array => [$flow->flowId->value, $flow->expiresAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u'), $flow->flowAttemptsRemaining],
                $view->liveFlows,
            ),
            'x' => $view->exhausted,
            'n' => $view->nextStartAllowedAt?->setTimezone($utc)->format('Y-m-d\TH:i:s.u'),
        ], JSON_THROW_ON_ERROR);
    }

    private static function decode(string $raw): ?FlowView
    {
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data) || !is_array($data['l'] ?? null)) {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $flows = [];

        foreach ($data['l'] as $row) {
            if (!is_array($row) || !is_int($row[0] ?? null) || !is_string($row[1] ?? null) || !is_int($row[2] ?? null)) {
                return null;
            }

            $at = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u', $row[1], $utc);

            if ($at === false) {
                return null;
            }

            $flows[] = new LiveFlow(new FlowId($row[0]), $at, $row[2]);
        }

        $next = null;

        if (is_string($data['n'] ?? null)) {
            $next = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u', $data['n'], $utc);

            if ($next === false) {
                return null;
            }
        }

        return new FlowView($flows, ($data['x'] ?? false) === true, $next);
    }
}
