<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Adapter\Redis\RedisReadCache;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * NOT conformant, on purpose: the same adapter as {@see RedisReadCache} whose `put` compares the generation and sets
 * the entry in two separate commands, the way an adapter without WATCH or Lua would, with a hook between the two so a test can place an invalidation
 * exactly there. It exists only as the negative control of the atomicity test: it must be caught storing an entry
 * under a generation that is no longer current.
 */
final class RacyRedisReadCache implements VerificationReadCacheInterface
{
    private readonly RedisReadCache $real;

    public function __construct(
        private readonly RespClient $client,
        private readonly string $prefix,
        private readonly ?\Closure $betweenCheckAndSet = null,
    ) {
        $this->real = Fixtures::cache($client, $prefix);
    }

    public function beginRead(ActorKey $actor): ReadToken
    {
        return $this->real->beginRead($actor);
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        return $this->real->get($actor, $purpose);
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        $canonical = $token->actor->canonical();

        if ($this->client->command('GET', $this->prefix . 'g:' . $canonical) !== $token->generation) {
            return false;
        }

        if ($this->betweenCheckAndSet !== null) {
            ($this->betweenCheckAndSet)();
        }

        $this->client->command('SET', $this->prefix . 'e:' . $canonical . ':' . $purpose->value, Inspector::payload($token->generation, $view), 'EX', $ttlSeconds);
        $this->client->command('SADD', $this->prefix . 'p:' . $canonical, $purpose->value);

        return true;
    }

    public function invalidateActor(ActorKey $actor): void
    {
        $this->real->invalidateActor($actor);
    }
}
