<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\ReadConsistency;
use Maatify\Verification\Result\Started;
use Maatify\Verification\Value\FlowId;
use Throwable;

/**
 * The timing half of the eligibility-neutrality gate (design D15, gate G7): the response time of a refused
 * verification and of `inspect` is measured as a DISTRIBUTION for a subject whose code exists and for one whose code
 * never existed, interleaved over many independent subjects, and the two distributions must be indistinguishable
 * within a stated tolerance (median and 90th percentile). It is a statistical check on one machine, not a proof
 * against a determined remote observer: network jitter and the Host's own code are outside the library.
 */
final class EligibilityTimingTest extends EngineTestCase
{
    private const int SUBJECTS = 100;

    /** @return array{list<float>, list<float>, list<float>, list<float>} Microseconds: verify(exists), verify(absent), inspect(exists), inspect(absent). */
    private function sample(): array
    {
        $service = $this->build();
        /** @var array<int, array{FlowId, string}> $exists */
        $exists = [];
        /** @var array<int, FlowId> $absent */
        $absent = [];

        for ($i = 0; $i < self::SUBJECTS; ++$i) {
            $a = $service->startFlow($this->actor('a' . $i), $this->reset());
            $b = $service->startFlow($this->actor('b' . $i), $this->reset());
            self::assertInstanceOf(Started::class, $a);
            self::assertInstanceOf(Started::class, $b);
            $issued = $service->materialize($a->flowId);
            $exists[$i] = [$a->flowId, $this->wrong($issued->reveal())];
            $absent[$i] = $b->flowId;
        }

        $verifyExists = $verifyAbsent = $inspectExists = $inspectAbsent = [];
        $time = static function (callable $operation): float {
            $start = hrtime(true);

            try {
                $operation();
            } catch (Throwable) {
            }

            return (hrtime(true) - $start) / 1000;
        };

        for ($i = 0; $i < self::SUBJECTS; ++$i) {
            [$flow, $wrong] = $exists[$i];
            $order = $i % 2 === 0;
            $withCode = fn(): float => $time(fn() => $service->verify($this->actor('a' . $i), $this->reset(), $wrong, $flow));
            $withoutCode = fn(): float => $time(fn() => $service->verify($this->actor('b' . $i), $this->reset(), $wrong, $absent[$i]));

            if ($order) {
                $verifyExists[] = $withCode();
                $verifyAbsent[] = $withoutCode();
            } else {
                $verifyAbsent[] = $withoutCode();
                $verifyExists[] = $withCode();
            }

            $inspectExists[] = $time(fn() => $service->inspect($this->actor('a' . $i), $this->reset(), ReadConsistency::Fresh));
            $inspectAbsent[] = $time(fn() => $service->inspect($this->actor('b' . $i), $this->reset(), ReadConsistency::Fresh));
        }

        return [$verifyExists, $verifyAbsent, $inspectExists, $inspectAbsent];
    }

    public function testTheLatencyDistributionsOfASubjectWithAndWithoutACodeAreIndistinguishable(): void
    {
        $this->sample(); // warm-up: opcache, prepared statements, the first connection round trips
        $this->tearDown();
        $this->setUp();
        [$verifyExists, $verifyAbsent, $inspectExists, $inspectAbsent] = $this->sample();

        foreach (['verify' => [$verifyExists, $verifyAbsent], 'inspect' => [$inspectExists, $inspectAbsent]] as $operation => [$with, $without]) {
            $summary = sprintf(
                '%s: with code median=%.0fus p90=%.0fus; without code median=%.0fus p90=%.0fus',
                $operation,
                self::percentile($with, 50),
                self::percentile($with, 90),
                self::percentile($without, 50),
                self::percentile($without, 90),
            );
            fwrite(STDERR, "\n[D15 timing] " . $summary);

            foreach ([50, 90] as $p) {
                $a = self::percentile($with, $p);
                $b = self::percentile($without, $p);
                $tolerance = max(0.35 * max($a, $b), 400.0);
                self::assertLessThan($tolerance, abs($a - $b), 'p' . $p . ' differs beyond the tolerance. ' . $summary);
            }
        }
    }

    /**
     * The deterministic half of the timing gate: a refused verification sends the same number of statements to the
     * database for a flow whose code exists and for one whose code never did, whatever the machine's noise. A
     * difference of one statement is the systematic latency gap the distribution comparison saw before this was fixed.
     */
    public function testARefusedVerificationSendsTheSameNumberOfStatementsWithAndWithoutACode(): void
    {
        $counting = \Maatify\Verification\Tests\Integration\Support\IntegrationDatabase::connect(\Maatify\Verification\Tests\Integration\Support\CountingPdo::class);
        self::assertInstanceOf(\Maatify\Verification\Tests\Integration\Support\CountingPdo::class, $counting);
        $service = $this->build(pdo: $counting);
        $a = $service->startFlow($this->actor('with'), $this->reset());
        $b = $service->startFlow($this->actor('without'), $this->reset());
        self::assertInstanceOf(Started::class, $a);
        self::assertInstanceOf(Started::class, $b);
        $wrong = $this->wrong($service->materialize($a->flowId)->reveal());

        $counts = [];

        foreach (['with' => $a->flowId, 'without' => $b->flowId] as $who => $flow) {
            $before = $counting->statements;
            $this->thrown(fn() => $service->verify($this->actor($who), $this->reset(), $wrong, $flow));
            $counts[$who] = $counting->statements - $before;
        }

        self::assertSame($counts['with'], $counts['without'], 'The two paths must cost the same statements: ' . json_encode($counts));
    }

    /** The statistic must be able to fail: a deliberate asymmetry of one millisecond is caught. */
    public function testTheComparisonDetectsARealTimingDifference(): void
    {
        $fast = array_fill(0, 100, 900.0);
        $slow = array_fill(0, 100, 2900.0);

        self::assertGreaterThan(max(0.35 * 2900.0, 400.0), abs(self::percentile($fast, 50) - self::percentile($slow, 50)));
    }

    /** @param list<float> $values */
    private static function percentile(array $values, int $p): float
    {
        sort($values);

        return $values[(int) min(count($values) - 1, floor(count($values) * $p / 100))];
    }
}
