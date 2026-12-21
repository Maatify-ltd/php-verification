<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract\Conformance;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Throwable;

/**
 * The behavioral checks every {@see VerificationReadCacheInterface} must pass before it is used for `Cached`
 * reads (design D17, F19-03). It is plain PHP with no test framework, so a package that ships its own adapter
 * can run it from its own tests: `failures(...)` returns what went wrong, and an empty list means conformant.
 *
 * It proves the sequential contract: the generation guard, the isolation of actors and purposes, the lifetime and
 * the fidelity of a stored view. The atomicity of `put` under real concurrency cannot be shown from one process:
 * the adapter's own tests must race `put` against `invalidateActor` on the real backend.
 */
final class ReadCacheConformance
{
    /**
     * @param Closure(): VerificationReadCacheInterface $factory Builds a cache with no entries; called once per check.
     * @param Closure(int): void|null $passSeconds Lets `$seconds` pass for the cache (advance its clock or sleep);
     *                                             without it the lifetime check is skipped.
     *
     * @return list<string> One line per violated rule; empty when the cache conforms.
     */
    public static function failures(Closure $factory, ?Closure $passSeconds = null): array
    {
        $failures = [];
        $checks = [
            'a miss is null, never an error' => self::miss(...),
            'a stored view comes back unchanged' => self::roundTrip(...),
            'a put with a stale token is refused and stores nothing' => self::staleToken(...),
            'a token observed before an invalidation never refills the cache, a new one does' => self::refill(...),
            'an invalidation drops every purpose of the actor' => self::dropsAllPurposes(...),
            'a purpose never reads another purpose' => self::purposesAreIsolated(...),
            'actors never share a generation or an entry' => self::actorsAreIsolated(...),
            'invalidating twice, or an actor with nothing cached, is harmless' => self::invalidationIsIdempotent(...),
            'a put with a non-positive lifetime stores nothing' => self::nonPositiveLifetime(...),
        ];

        foreach ($checks as $rule => $check) {
            try {
                $problem = $check($factory);
            } catch (Throwable $exception) {
                $problem = 'threw ' . $exception::class;
            }

            if ($problem !== null) {
                $failures[] = $rule . ': ' . $problem;
            }
        }

        if ($passSeconds !== null) {
            try {
                $problem = self::lifetime($factory, $passSeconds);
            } catch (Throwable $exception) {
                $problem = 'threw ' . $exception::class;
            }

            if ($problem !== null) {
                $failures[] = 'an entry disappears once its lifetime has passed: ' . $problem;
            }
        }

        return $failures;
    }

    private static function actor(string $type = 'customer', string $id = '12'): ActorKey
    {
        return new ActorKey(new ActorType($type), $id);
    }

    private static function purpose(string $name = 'email_verification'): VerificationPurpose
    {
        return new VerificationPurpose($name);
    }

    private static function view(int $flow = 7): FlowViewDTO
    {
        $zone = new DateTimeZone('UTC');

        return new FlowViewDTO(
            [new LiveFlowDTO(new FlowId($flow), new DateTimeImmutable('2026-06-01 10:10:00.123456', $zone), 2)],
            true,
            new DateTimeImmutable('2026-06-01 10:01:00.5', $zone),
        );
    }

    private static function same(FlowViewDTO $a, FlowViewDTO $b): bool
    {
        if ($a->exhausted !== $b->exhausted || count($a->liveFlows) !== count($b->liveFlows)) {
            return false;
        }

        foreach ($a->liveFlows as $index => $flow) {
            $other = $b->liveFlows[$index];

            if ($flow->flowId->value !== $other->flowId->value || $flow->flowAttemptsRemaining !== $other->flowAttemptsRemaining
                || $flow->expiresAt->format('Y-m-d H:i:s.u') !== $other->expiresAt->format('Y-m-d H:i:s.u')) {
                return false;
            }
        }

        $next = $a->nextStartAllowedAt;
        $otherNext = $b->nextStartAllowedAt;

        return $next === null || $otherNext === null
            ? $next === $otherNext
            : $next->format('Y-m-d H:i:s.u') === $otherNext->format('Y-m-d H:i:s.u');
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function miss(Closure $factory): ?string
    {
        $cache = $factory();

        return $cache->get(self::actor(), self::purpose()) === null ? null : 'an empty cache returned a view';
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function roundTrip(Closure $factory): ?string
    {
        $cache = $factory();
        $actor = self::actor();
        $token = $cache->beginRead($actor);

        if (!$cache->put($token, self::purpose(), self::view(), 60)) {
            return 'a put with the current token was refused';
        }

        $read = $cache->get($actor, self::purpose());

        return $read !== null && self::same($read, self::view()) ? null : 'the view read back differs from the one stored';
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function staleToken(Closure $factory): ?string
    {
        $cache = $factory();
        $actor = self::actor();
        $token = $cache->beginRead($actor);
        $cache->invalidateActor($actor);

        if ($cache->put($token, self::purpose(), self::view(), 60)) {
            return 'a put whose token predates an invalidation returned true';
        }

        return $cache->get($actor, self::purpose()) === null ? null : 'a refused put left an entry';
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function refill(Closure $factory): ?string
    {
        $cache = $factory();
        $actor = self::actor();
        $old = $cache->beginRead($actor);
        $cache->invalidateActor($actor);
        $new = $cache->beginRead($actor);

        if ($old->generation === $new->generation) {
            return 'the generation did not change on invalidation';
        }

        if ($cache->put($old, self::purpose(), self::view(1), 60)) {
            return 'the old token was accepted after a new generation was observed';
        }

        if (!$cache->put($new, self::purpose(), self::view(2), 60)) {
            return 'the new token was refused';
        }

        $read = $cache->get($actor, self::purpose());

        return $read !== null && self::same($read, self::view(2)) ? null : 'the entry is not the one the new token stored';
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function dropsAllPurposes(Closure $factory): ?string
    {
        $cache = $factory();
        $actor = self::actor();
        $token = $cache->beginRead($actor);
        $cache->put($token, self::purpose('email_verification'), self::view(), 60);
        $cache->put($token, self::purpose('password_reset'), self::view(), 60);
        $cache->invalidateActor($actor);

        return $cache->get($actor, self::purpose('email_verification')) === null
            && $cache->get($actor, self::purpose('password_reset')) === null
            ? null
            : 'an entry survived the invalidation';
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function purposesAreIsolated(Closure $factory): ?string
    {
        $cache = $factory();
        $actor = self::actor();
        $cache->put($cache->beginRead($actor), self::purpose('email_verification'), self::view(), 60);

        return $cache->get($actor, self::purpose('password_reset')) === null ? null : 'another purpose read the entry';
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function actorsAreIsolated(Closure $factory): ?string
    {
        $cache = $factory();
        $a = self::actor('type_a', '12');
        $others = [self::actor('type_b', '12'), self::actor('type_a', '123'), self::actor('type_a', '1')];
        $cache->put($cache->beginRead($a), self::purpose(), self::view(), 60);

        foreach ($others as $other) {
            if ($cache->get($other, self::purpose()) !== null) {
                return $other->canonical() . ' read the entry of ' . $a->canonical();
            }
        }

        $tokens = array_map(static fn(ActorKey $other) => $cache->beginRead($other), $others);
        $cache->invalidateActor($a);

        foreach ($tokens as $index => $token) {
            if (!$cache->put($token, self::purpose(), self::view(), 60)) {
                return 'the invalidation of ' . $a->canonical() . ' moved the generation of ' . $others[$index]->canonical();
            }
        }

        return null;
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function invalidationIsIdempotent(Closure $factory): ?string
    {
        $cache = $factory();
        $cache->invalidateActor(self::actor());
        $cache->invalidateActor(self::actor());
        $token = $cache->beginRead(self::actor());

        return $cache->put($token, self::purpose(), self::view(), 60) ? null : 'a put after repeated invalidations was refused';
    }

    /** @param Closure(): VerificationReadCacheInterface $factory */
    private static function nonPositiveLifetime(Closure $factory): ?string
    {
        $cache = $factory();
        $actor = self::actor();

        foreach ([0, -5] as $ttl) {
            $stored = false;

            try {
                $stored = $cache->put($cache->beginRead($actor), self::purpose(), self::view(), $ttl);
            } catch (Throwable) {
                // Refusing by exception is as safe as refusing by `false`.
            }

            if ($stored || $cache->get($actor, self::purpose()) !== null) {
                return 'a lifetime of ' . $ttl . ' stored an entry';
            }
        }

        return null;
    }

    /**
     * @param Closure(): VerificationReadCacheInterface $factory
     * @param Closure(int): void $passSeconds
     */
    private static function lifetime(Closure $factory, Closure $passSeconds): ?string
    {
        $cache = $factory();
        $actor = self::actor();
        $cache->put($cache->beginRead($actor), self::purpose(), self::view(), 2);
        $before = $cache->get($actor, self::purpose());

        if ($before === null) {
            return 'the entry was gone before its lifetime passed';
        }

        $passSeconds(4);
        $after = $cache->get($actor, self::purpose());

        return $after === null ? null : 'the entry outlived its lifetime';
    }
}
