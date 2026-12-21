<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Throttle;

use Closure;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Contract\Conformance\IssuanceThrottleConformance;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;

/**
 * The shared throttle suite must accept a correct throttle and catch each way of being wrong (plan 4أ item 12):
 * a suite that cannot fail proves nothing.
 */
/** A mutable clock the reference throttle reads. */
final class FakeNow
{
    public function __construct(public int $now) {}
}

final class IssuanceThrottleConformanceTest extends TestCase
{
    /**
     * A reference throttle over a fake clock. The flags switch on one defect each.
     *
     * @param array<int, int> $limits
     */
    private static function throttle(array $limits, FakeNow $clock, bool $neverRefuse = false, bool $sharedActors = false, bool $sharedPurposes = false, bool $firstWindowOnly = false, bool $refusalConsumes = false, bool $zeroWait = false): IssuanceThrottleInterface
    {
        ksort($limits);
        $windows = $firstWindowOnly ? array_slice($limits, 0, 1, true) : $limits;

        return new class ($windows, $clock, $neverRefuse, $sharedActors, $sharedPurposes, $refusalConsumes, $zeroWait) implements IssuanceThrottleInterface {
            /** @var array<string, list<int>> */
            private array $calls = [];

            /** @param array<int, int> $limits */
            public function __construct(private readonly array $limits, private readonly FakeNow $clock, private readonly bool $neverRefuse, private readonly bool $sharedActors, private readonly bool $sharedPurposes, private readonly bool $refusalConsumes, private readonly bool $zeroWait) {}

            public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
            {
                $key = ($this->sharedActors ? '' : $actorId) . '|' . ($this->sharedPurposes ? '' : $purpose->value);
                $now = $this->clock->now;
                $wait = 0;

                foreach ($this->limits as $window => $allowed) {
                    $inside = array_values(array_filter($this->calls[$key] ?? [], static fn(int $at): bool => $at > $now - $window));

                    if (count($inside) >= $allowed) {
                        $wait = max($wait, $inside[count($inside) - $allowed] + $window - $now);
                    }
                }

                if ($wait > 0 && !$this->neverRefuse) {
                    if ($this->refusalConsumes) {
                        $this->calls[$key][] = $now;
                    }

                    throw new VerificationRateLimitedException($this->zeroWait ? 0 : $wait);
                }

                $this->calls[$key][] = $now;
            }
        };
    }

    /**
     * @param array<mixed> $limits
     *
     * @return array<int, int>
     */
    private static function windows(array $limits): array
    {
        $windows = [];

        foreach ($limits as $window => $allowed) {
            $windows[(int) $window] = is_int($allowed) ? $allowed : 0;
        }

        return $windows;
    }

    /** @return array{Closure(array<mixed>): IssuanceThrottleInterface, Closure(int): void} */
    private static function harness(bool ...$defects): array
    {
        $clock = new FakeNow(1_000_000);

        $factory = static fn(array $limits): IssuanceThrottleInterface => self::throttle(self::windows($limits), $clock, ...$defects);

        return [
            $factory,
            static function (int $seconds) use ($clock): void {
                $clock->now += $seconds;
            },
        ];
    }

    public function testACorrectThrottleConforms(): void
    {
        [$factory, $pass] = self::harness();

        self::assertSame([], IssuanceThrottleConformance::failures($factory, $pass));
    }

    /** @return iterable<string, array{string, string}> */
    public static function defects(): iterable
    {
        yield 'never refuses' => ['neverRefuse', 'the call over the limit is refused with a positive wait'];
        yield 'actors share a limit' => ['sharedActors', 'actors never share a limit'];
        yield 'purposes share a limit' => ['sharedPurposes', 'purposes never share a limit'];
        yield 'only the first window applies' => ['firstWindowOnly', 'a stricter window refuses even when a wider one has room'];
        yield 'a refusal consumes' => ['refusalConsumes', 'a refused call consumes nothing'];
        yield 'a zero wait' => ['zeroWait', 'the call over the limit is refused with a positive wait'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('defects')]
    public function testEachDefectIsCaughtByItsRule(string $defect, string $rule): void
    {
        $flags = [$defect => true];
        [$factory, $pass] = self::harness(...$flags);

        $failures = IssuanceThrottleConformance::failures($factory, $pass);

        self::assertNotSame([], array_filter($failures, static fn(string $line): bool => str_starts_with($line, $rule)), $defect . ' must break "' . $rule . '", got: ' . implode(' | ', $failures));
    }

    public function testAThrottleThatNeverReopensIsCaughtOnlyWhenTimeCanPass(): void
    {
        $clock = new FakeNow(1);
        $stuck = static fn(array $limits): IssuanceThrottleInterface => self::throttle(self::windows($limits), $clock);

        self::assertSame([], IssuanceThrottleConformance::failures($stuck), 'Without a way to pass time the reopening check is skipped.');
        self::assertNotSame([], IssuanceThrottleConformance::failures($stuck, static function (int $seconds): void {}), 'A clock that does not move never reopens the window.');
    }

    public function testAThrowingFactoryIsAFailureNotACrash(): void
    {
        $failures = IssuanceThrottleConformance::failures(static function (array $limits): IssuanceThrottleInterface {
            throw new \RuntimeException('no backend');
        });

        self::assertCount(6, $failures);
    }
}
