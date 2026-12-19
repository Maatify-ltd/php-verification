<?php

declare(strict_types=1);

namespace Maatify\Verification\Cache;

use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Contract\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Result\FlowView;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\VerificationPurpose;

/**
 * A conformant read cache that lives in the memory of one PHP process. Its generation never repeats within the
 * instance, so a token observed before an invalidation can never match afterwards.
 *
 * It is the reference implementation of the contract and the test double of the conformance suite; it shares
 * nothing between processes, so it only helps a long-running worker or a test. Single-threaded PHP makes each
 * method atomic. Memory stays bounded by what is live: every `put` sweeps the entries whose lifetime has passed,
 * and an invalidation forgets the actor's generation (a token observed before it can never match a later one).
 */
final class InMemoryReadCache implements VerificationReadCacheInterface
{
    /** @var array<string, string> Actor canonical form to its generation. */
    private array $generations = [];

    /** @var array<string, array<string, array{FlowView, int}>> Actor canonical form, purpose, view and expiry. */
    private array $entries = [];

    private int $counter = 0;

    public function __construct(private readonly ClockInterface $clock) {}

    public function beginRead(ActorKey $actor): ReadToken
    {
        return new ReadToken($actor, $this->generationOf($actor->canonical()));
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowView
    {
        $key = $actor->canonical();
        $entry = $this->entries[$key][$purpose->value] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry[1] <= $this->clock->now()->getTimestamp()) {
            unset($this->entries[$key][$purpose->value]);

            return null;
        }

        return $entry[0];
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowView $view, int $ttlSeconds): bool
    {
        $key = $token->actor->canonical();

        if ($ttlSeconds < 1 || $token->generation !== $this->generationOf($key)) {
            return false;
        }

        $now = $this->clock->now()->getTimestamp();
        $this->sweep($now);
        $this->entries[$key][$purpose->value] = [$view, $now + $ttlSeconds];

        return true;
    }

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

    private function generationOf(string $key): string
    {
        return $this->generations[$key] ??= (string) ++$this->counter;
    }
}
