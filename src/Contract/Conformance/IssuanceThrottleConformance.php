<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract\Conformance;

use Closure;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Throwable;

/**
 * The sequential checks every {@see IssuanceThrottleInterface} that sets a limit must pass: consumption up to the
 * limit, a refusal that carries a positive wait, no consumption by a refused call, isolation of actors and purposes,
 * and reopening of the window as time passes. It is plain PHP with no test framework, so a package that ships its own
 * throttle can run it: `failures(...)` returns what went wrong, and an empty list means conformant.
 *
 * It cannot prove atomicity between concurrent callers or fail-closed behaviour of a backend: the adapter's own tests
 * must race real processes against the real backend and break its connection.
 */
final class IssuanceThrottleConformance
{
    /**
     * @param Closure(array<int, int>): IssuanceThrottleInterface $factory Builds an empty throttle whose limits
     *        for the actor type `customer` and the purposes `email_verification` and `password_reset` are the
     *        given `window seconds => allowed attempts`; called once per check.
     * @param Closure(int): void|null $passSeconds Lets `$seconds` pass for the throttle (advance its clock or
     *        sleep); without it the two checks that need time to pass are skipped.
     *
     * @return list<string> One line per violated rule; empty when the throttle conforms.
     */
    public static function failures(Closure $factory, ?Closure $passSeconds = null): array
    {
        $failures = [];
        $checks = [
            'calls up to the limit are allowed' => self::allowsUpToTheLimit(...),
            'the call over the limit is refused with a positive wait' => self::refusesOverTheLimit(...),
            'a refused call consumes nothing' => self::refusalConsumesNothing(...),
            'actors never share a limit' => self::actorsAreIsolated(...),
            'purposes never share a limit' => self::purposesAreIsolated(...),
            'a stricter window refuses even when a wider one has room' => self::everyWindowApplies(...),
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
                $problem = self::reopens($factory, $passSeconds);
            } catch (Throwable $exception) {
                $problem = 'threw ' . $exception::class;
            }

            if ($problem !== null) {
                $failures[] = 'the window reopens as time passes: ' . $problem;
            }
        }

        if ($passSeconds !== null) {
            try {
                $problem = self::refusalConsumesNothingOverTime($factory, $passSeconds);
            } catch (Throwable $exception) {
                $problem = 'threw ' . $exception::class;
            }

            if ($problem !== null) {
                $failures[] = 'a refused call consumes nothing: ' . $problem;
            }
        }

        return $failures;
    }

    /**
     * The wait in seconds when refused, or `null` when the call was allowed.
     *
     * @phpstan-impure
     */
    private static function attempt(IssuanceThrottleInterface $throttle, string $id = '42', string $purpose = 'email_verification'): ?int
    {
        $wait = null;

        try {
            $throttle->assertAllowed(new ActorType('customer'), $id, new VerificationPurpose($purpose));
        } catch (VerificationRateLimitedException $exception) {
            $wait = $exception->retryAfterSeconds;
        }

        return $wait;
    }

    /** @param Closure(array<int, int>): IssuanceThrottleInterface $factory */
    private static function allowsUpToTheLimit(Closure $factory): ?string
    {
        $throttle = $factory([3600 => 3]);

        for ($call = 1; $call <= 3; ++$call) {
            if (self::attempt($throttle) !== null) {
                return 'call ' . $call . ' of 3 was refused';
            }
        }

        return null;
    }

    /** @param Closure(array<int, int>): IssuanceThrottleInterface $factory */
    private static function refusesOverTheLimit(Closure $factory): ?string
    {
        $throttle = $factory([3600 => 2]);
        self::attempt($throttle);
        self::attempt($throttle);
        $wait = self::attempt($throttle);

        return $wait === null ? 'the third call was allowed' : ($wait < 1 ? 'the wait was not positive' : null);
    }

    /** @param Closure(array<int, int>): IssuanceThrottleInterface $factory */
    private static function refusalConsumesNothing(Closure $factory): ?string
    {
        $throttle = $factory([3600 => 1]);
        self::attempt($throttle);
        $first = self::attempt($throttle);
        $second = self::attempt($throttle);

        if ($first === null || $second === null) {
            return 'a call over the limit was allowed';
        }

        return $second > $first ? 'a refused call extended the wait' : null;
    }

    /** @param Closure(array<int, int>): IssuanceThrottleInterface $factory */
    private static function actorsAreIsolated(Closure $factory): ?string
    {
        $throttle = $factory([3600 => 1]);
        self::attempt($throttle, '42');

        return self::attempt($throttle, '43') === null ? null : 'another actor was refused';
    }

    /** @param Closure(array<int, int>): IssuanceThrottleInterface $factory */
    private static function purposesAreIsolated(Closure $factory): ?string
    {
        $throttle = $factory([3600 => 1]);
        self::attempt($throttle, '42', 'email_verification');

        return self::attempt($throttle, '42', 'password_reset') === null ? null : 'another purpose was refused';
    }

    /** @param Closure(array<int, int>): IssuanceThrottleInterface $factory */
    private static function everyWindowApplies(Closure $factory): ?string
    {
        $throttle = $factory([3600 => 5, 86400 => 1]);
        self::attempt($throttle);

        return self::attempt($throttle) === null ? 'the 1-per-day window did not apply' : null;
    }

    /**
     * @param Closure(array<int, int>): IssuanceThrottleInterface $factory
     * @param Closure(int): void $passSeconds
     */
    private static function reopens(Closure $factory, Closure $passSeconds): ?string
    {
        $throttle = $factory([1 => 1]);
        self::attempt($throttle);

        if (self::attempt($throttle) === null) {
            return 'the second call within the window was allowed';
        }

        $passSeconds(2);

        return self::attempt($throttle) === null ? null : 'the call after the window was refused';
    }

    /**
     * A refusal that was recorded would keep the window shut after the one real call expires; with time moving this is
     * the only way to see it, because at a single instant a recorded refusal changes no wait.
     *
     * @param Closure(array<int, int>): IssuanceThrottleInterface $factory
     * @param Closure(int): void $passSeconds
     */
    private static function refusalConsumesNothingOverTime(Closure $factory, Closure $passSeconds): ?string
    {
        $throttle = $factory([4 => 1]);
        self::attempt($throttle);
        $passSeconds(2);

        if (self::attempt($throttle) === null) {
            return 'a call inside the window was allowed';
        }

        $passSeconds(2);

        return self::attempt($throttle) === null ? null : 'a refused call kept the window shut after the real call expired';
    }
}
