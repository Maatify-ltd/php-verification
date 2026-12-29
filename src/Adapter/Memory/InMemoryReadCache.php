<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Memory;

use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * A conformant read cache that lives in the memory of one PHP process. Its generation never repeats within the
 * instance, so a token observed before an invalidation can never match afterwards.
 *
 * It is the reference implementation of the contract and the test double of the conformance suite; it shares nothing
 * between processes, so it only helps a long-running worker or a test. Single-threaded PHP makes each method atomic.
 * Memory stays bounded by what is live: every accepted `put` sweeps the entries whose lifetime has passed, an
 * invalidation forgets the actor's generation, and once more than {@see self::PRUNE_THRESHOLD} generations are tracked
 * a read forgets those of actors that hold no live entry. Forgetting a generation is always safe: generations never
 * repeat, so a token observed before it can never match the next one; the only cost is that a `put` still holding such
 * a token is refused and the next read stores normally.
 *
 * A method that needs the clock reads it first and then checks and changes its state with no call out in between. The
 * clock is the one collaborator, and one that yields (a fiber, an event loop) could otherwise let an invalidation or
 * another `put` run between the generation check and the write, and an old view would be stored after the
 * invalidation.
 */
final class InMemoryReadCache implements VerificationReadCacheInterface
{
    /** Tracked generations above which a read forgets the idle ones. */
    private const int PRUNE_THRESHOLD = 1024;

    /** @var array<string, string> Actor canonical form to its generation. */
    private array $generations = [];

    /** @var array<string, array<string, array{FlowViewDTO, int}>> Actor canonical form, purpose, view and expiry. */
    private array $entries = [];

    /** The last generation handed out. It only grows, so no generation is ever used twice. */
    private int $counter = 0;

    public function __construct(private readonly ClockInterface $clock) {}

    /**
     * The actor's generation, registered now when it has none. It may forget the generations of idle actors, as the
     * class describes.
     */
    public function beginRead(ActorKey $actor): ReadToken
    {
        $now = $this->clock->now()->getTimestamp();
        $key = $actor->canonical();
        $token = new ReadToken($actor, $this->generationOf($key));

        if (count($this->generations) > self::PRUNE_THRESHOLD) {
            $this->forgetIdleGenerations($key, $now);
        }

        return $token;
    }

    /** The cached view, or `null` on a miss; an entry whose lifetime has passed is a miss and is dropped. */
    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        $now = $this->clock->now()->getTimestamp();
        $key = $actor->canonical();
        $entry = $this->entries[$key][$purpose->value] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry[1] <= $now) {
            unset($this->entries[$key][$purpose->value]);

            return null;
        }

        return $entry[0];
    }

    /**
     * Stores the view, or refuses with `false` when the token's generation is not the current one or the lifetime is
     * below one second.
     */
    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1) {
            return false;
        }

        // The clock is read before the generation is checked, so nothing can run between the check and the write.
        $now = $this->clock->now()->getTimestamp();
        $key = $token->actor->canonical();

        // A missing generation means the token was invalidated or forgotten: refuse, and register nothing.
        if (($this->generations[$key] ?? null) !== $token->generation) {
            return false;
        }

        $this->sweep($now);
        $this->entries[$key][$purpose->value] = [$view, $now + $ttlSeconds];

        return true;
    }

    /** Forgets the actor's generation and all of its entries. */
    public function invalidateActor(ActorKey $actor): void
    {
        $key = $actor->canonical();
        unset($this->generations[$key], $this->entries[$key]);
    }

    /** How many entries are held, expired ones included until the next `put` sweeps them; for diagnostics and tests. */
    public function entryCount(): int
    {
        return array_sum(array_map('count', $this->entries));
    }

    /** Drops every entry whose lifetime has passed. */
    private function sweep(int $now): void
    {
        foreach ($this->entries as $key => $purposes) {
            foreach ($purposes as $purpose => $entry) {
                if ($entry[1] <= $now) {
                    unset($this->entries[$key][$purpose]);
                }
            }

            if ($this->entries[$key] === []) {
                unset($this->entries[$key]);
            }
        }
    }

    /** Forgets the generation of every actor without a live entry, except the one being read. */
    private function forgetIdleGenerations(string $keep, int $now): void
    {
        $this->sweep($now);

        foreach (array_keys($this->generations) as $key) {
            if ($key !== $keep && !isset($this->entries[$key])) {
                unset($this->generations[$key]);
            }
        }
    }

    /** The actor's generation, registered now when it has none. */
    private function generationOf(string $key): string
    {
        return $this->generations[$key] ??= (string) ++$this->counter;
    }
}
