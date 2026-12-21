<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Cache;

use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/** A cache that breaks exactly one rule of the contract, to prove the conformance suite notices. */
final class BrokenCache implements VerificationReadCacheInterface
{
    /** @var array<string, string> */
    private array $generations = [];

    /** @var array<string, array{FlowViewDTO, int}> */
    private array $entries = [];

    private int $counter = 0;

    public function __construct(
        private readonly MutableClock $clock,
        private readonly bool $ignoreGeneration = false,
        private readonly bool $frozenGeneration = false,
        private readonly bool $keepEntries = false,
        private readonly bool $sharePurposes = false,
        private readonly bool $keyByIdOnly = false,
        private readonly bool $neverExpire = false,
        private readonly bool $acceptAnyTtl = false,
        private readonly bool $corruptViews = false,
    ) {}

    private function actorKey(ActorKey $actor): string
    {
        return $this->keyByIdOnly ? $actor->id : $actor->canonical();
    }

    private function entryKey(ActorKey $actor, VerificationPurpose $purpose): string
    {
        return $this->actorKey($actor) . '|' . ($this->sharePurposes ? '' : $purpose->value);
    }

    public function beginRead(ActorKey $actor): ReadToken
    {
        return new ReadToken($actor, $this->generations[$this->actorKey($actor)] ??= '1');
    }

    public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    {
        $entry = $this->entries[$this->entryKey($actor, $purpose)] ?? null;

        if ($entry === null || (!$this->neverExpire && $entry[1] <= $this->clock->now()->getTimestamp())) {
            return null;
        }

        $view = $entry[0];

        return $this->corruptViews ? new FlowViewDTO([new LiveFlowDTO(new FlowId(99), $this->clock->now(), 0)], false, null) : $view;
    }

    public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    {
        $key = $this->actorKey($token->actor);

        if (!$this->acceptAnyTtl && $ttlSeconds < 1) {
            return false;
        }

        if (!$this->ignoreGeneration && $token->generation !== ($this->generations[$key] ?? '1')) {
            return false;
        }

        $this->entries[$this->entryKey($token->actor, $purpose)] = [$view, $this->clock->now()->getTimestamp() + $ttlSeconds];

        return true;
    }

    public function invalidateActor(ActorKey $actor): void
    {
        $key = $this->actorKey($actor);

        if (!$this->frozenGeneration) {
            $this->generations[$key] = (string) ++$this->counter . 'x';
        }

        if (!$this->keepEntries) {
            foreach (array_keys($this->entries) as $entry) {
                if (str_starts_with($entry, $key . '|')) {
                    unset($this->entries[$entry]);
                }
            }
        }
    }
}
