<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Closure;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\DTO\FlowViewDTO;
use RuntimeException;
use UnexpectedValueException;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\ValueObject\FlowId;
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

    /**
     * Times each operation as it is made and checks AFTER the timed interval that it did what the contract says:
     * a refused `verify` throws exactly `InvalidVerificationCodeException`, and `inspect` returns the one live flow
     * with the attempts that remain. Anything else (an infrastructure error, a success, a different refusal) aborts
     * the sample, so a failing path can never contribute a latency. The optional `$around` runs inside the timed
     * interval around the real call; the negative witnesses use it to inject a delay or a failure.
     *
     * @param (Closure(string, bool, Closure(): mixed): mixed)|null $around operation name, with-code cohort, the real call
     * @param bool $prepareAbsent whether the flows without a code are prepared, or left as `startFlow` made them
     *
     * @return array{list<float>, list<float>, list<float>, list<float>} Microseconds: verify(exists), verify(absent), inspect(exists), inspect(absent).
     */
    private function sample(?Closure $around = null, bool $prepareAbsent = true): array
    {
        $service = $this->build();
        /** @var array<int, array{FlowId, string}> $exists */
        $exists = [];
        /** @var array<int, FlowId> $absent */
        $absent = [];

        for ($i = 0; $i < self::SUBJECTS; ++$i) {
            $a = $service->startFlow($this->actor('a' . $i), $this->reset());
            $b = $service->startFlow($this->actor('b' . $i), $this->reset());
            self::assertInstanceOf(StartedDTO::class, $a);
            self::assertInstanceOf(StartedDTO::class, $b);
            $issued = $service->materialize($a->flowId);
            $exists[$i] = [$a->flowId, $this->wrong($issued->reveal())];

            if ($prepareAbsent) {
                $service->prepareWithoutCode($b->flowId);
            }

            $absent[$i] = $b->flowId;
        }

        $verifyExists = $verifyAbsent = $inspectExists = $inspectAbsent = [];
        $measure = static function (string $operation, bool $withCode, Closure $call) use ($around): float {
            $result = null;
            $thrown = null;
            $start = hrtime(true);

            try {
                $result = $around === null ? $call() : $around($operation, $withCode, $call);
            } catch (Throwable $exception) {
                $thrown = $exception;
            }

            $microseconds = (hrtime(true) - $start) / 1000;

            if ($operation === 'verify') {
                if (!$thrown instanceof InvalidVerificationCodeException) {
                    throw new UnexpectedValueException('A timed verify must be refused with InvalidVerificationCodeException, got ' . ($thrown === null ? 'a success' : $thrown::class), 0, $thrown);
                }
            } elseif ($thrown !== null || !$result instanceof FlowViewDTO || count($result->liveFlows) !== 1 || $result->liveFlows[0]->flowAttemptsRemaining !== 2) {
                throw new UnexpectedValueException('A timed inspect must return the one live flow with 2 attempts left' . ($thrown === null ? '' : ', got ' . $thrown::class), 0, $thrown);
            }

            return $microseconds;
        };

        for ($i = 0; $i < self::SUBJECTS; ++$i) {
            [$flow, $wrong] = $exists[$i];
            $withCode = fn(): float => $measure('verify', true, fn() => $service->verify($this->actor('a' . $i), $this->reset(), $wrong, $flow));
            $withoutCode = fn(): float => $measure('verify', false, fn() => $service->verify($this->actor('b' . $i), $this->reset(), $wrong, $absent[$i]));
            $inspectWith = fn(): float => $measure('inspect', true, fn() => $service->inspect($this->actor('a' . $i), $this->reset(), ReadConsistencyEnum::Fresh));
            $inspectWithout = fn(): float => $measure('inspect', false, fn() => $service->inspect($this->actor('b' . $i), $this->reset(), ReadConsistencyEnum::Fresh));

            // The cohort that goes first alternates for both operations, so a drift in position cancels out.
            if ($i % 2 === 0) {
                $verifyExists[] = $withCode();
                $verifyAbsent[] = $withoutCode();
                $inspectExists[] = $inspectWith();
                $inspectAbsent[] = $inspectWithout();
            } else {
                $verifyAbsent[] = $withoutCode();
                $verifyExists[] = $withCode();
                $inspectAbsent[] = $inspectWithout();
                $inspectExists[] = $inspectWith();
            }
        }

        return [$verifyExists, $verifyAbsent, $inspectExists, $inspectAbsent];
    }

    /**
     * @param list<float> $with
     * @param list<float> $without
     *
     * @return list<string> What differs beyond the tolerance (median and 90th percentile); empty when comparable.
     */
    private static function violations(string $operation, array $with, array $without): array
    {
        $summary = sprintf(
            '%s: with code median=%.0fus p90=%.0fus; without code median=%.0fus p90=%.0fus',
            $operation,
            self::percentile($with, 50),
            self::percentile($with, 90),
            self::percentile($without, 50),
            self::percentile($without, 90),
        );
        $found = [];

        foreach ([50, 90] as $p) {
            $a = self::percentile($with, $p);
            $b = self::percentile($without, $p);

            if (abs($a - $b) >= max(0.35 * max($a, $b), 400.0)) {
                $found[] = 'p' . $p . ' differs beyond the tolerance. ' . $summary;
            }
        }

        fwrite(STDERR, "\n[D15 timing] " . $summary);

        return $found;
    }

    public function testTheLatencyDistributionsOfASubjectWithAndWithoutACodeAreIndistinguishable(): void
    {
        $this->sample(); // warm-up: opcache, prepared statements, the first connection round trips
        $this->tearDown();
        $this->setUp();
        [$verifyExists, $verifyAbsent, $inspectExists, $inspectAbsent] = $this->sample();

        self::assertSame([], self::violations('verify', $verifyExists, $verifyAbsent));
        self::assertSame([], self::violations('inspect', $inspectExists, $inspectAbsent));
    }

    /** The same comparison against flows that were never prepared, which stay supported. */
    public function testTheLatencyDistributionsAgainstAFlowThatWasNeverPreparedAreIndistinguishable(): void
    {
        $this->sample(prepareAbsent: false);
        $this->tearDown();
        $this->setUp();
        [$verifyExists, $verifyAbsent, $inspectExists, $inspectAbsent] = $this->sample(prepareAbsent: false);

        self::assertSame([], self::violations('verify (not prepared)', $verifyExists, $verifyAbsent));
        self::assertSame([], self::violations('inspect (not prepared)', $inspectExists, $inspectAbsent));
    }

    /**
     * Times the preparation itself, `materialize` for one cohort and `$absent` for the other, over fresh interleaved
     * subjects whose first position alternates. Nothing pauses and nobody competes, so this is the work and not a wait
     * (the wait is proven in {@see PrepareWithoutCodeTest}).
     *
     * @param Closure(FlowId): void $absent
     *
     * @return array{list<float>, list<float>} Microseconds: with a code, without one.
     */
    private function samplePreparation(string $prefix, Closure $absent): array
    {
        $flows = [];

        for ($i = 0; $i < self::SUBJECTS; ++$i) {
            foreach (['a', 'b'] as $cohort) {
                $started = $this->service->startFlow($this->actor($prefix . $cohort . $i), $this->reset());
                self::assertInstanceOf(StartedDTO::class, $started);
                $flows[$i][$cohort] = $started->flowId;
            }
        }

        $times = ['a' => [], 'b' => []];

        foreach ($flows as $i => $pair) {
            foreach ($i % 2 === 0 ? ['a', 'b'] : ['b', 'a'] as $cohort) {
                $start = hrtime(true);

                if ($cohort === 'a') {
                    $this->service->materialize($pair['a']);
                } else {
                    $absent($pair['b']);
                }

                $times[$cohort][] = (hrtime(true) - $start) / 1000;
            }
        }

        return [$times['a'], $times['b']];
    }

    public function testTheLatencyDistributionsOfPreparingWithAndWithoutACodeAreIndistinguishable(): void
    {
        $this->samplePreparation('warm', $this->service->prepareWithoutCode(...));
        [$with, $without] = $this->samplePreparation('real', $this->service->prepareWithoutCode(...));

        self::assertSame(4 * self::SUBJECTS, $this->countRows(\Maatify\Verification\Repository\Pdo\Tables::CODES), 'Every timed call really prepared its flow.');
        self::assertSame([], self::violations('prepare', $with, $without));
    }

    /** The control: the pattern that prepares only the subjects with a code is caught by the same comparison. */
    public function testSkippingThePreparationOfOneCohortIsCaught(): void
    {
        $this->samplePreparation('warm', $this->service->prepareWithoutCode(...));
        [$with, $without] = $this->samplePreparation('real', static function (FlowId $flow): void {});

        self::assertNotSame([], self::violations('prepare (skipped without-code cohort)', $with, $without));
    }

    /** F11-R1-02 witness: a real delay inside the inspect path of one cohort is caught by the comparison. */
    public function testARealDelayInTheInspectPathOfOneCohortIsCaught(): void
    {
        [, , $inspectExists, $inspectAbsent] = $this->sample(static function (string $operation, bool $withCode, Closure $call): mixed {
            if ($operation === 'inspect' && $withCode) {
                usleep(3000);
            }

            return $call();
        });

        self::assertNotSame([], self::violations('inspect (delayed with-code cohort)', $inspectExists, $inspectAbsent));
    }

    /** F11-R1-02: the cohort that is timed first alternates for `inspect` as well as for `verify`. */
    public function testTheCohortThatGoesFirstAlternatesForBothOperations(): void
    {
        $order = ['verify' => [], 'inspect' => []];
        $this->sample(static function (string $operation, bool $withCode, Closure $call) use (&$order): mixed {
            $order[$operation][] = $withCode;

            return $call();
        });

        foreach ($order as $operation => $sequence) {
            self::assertCount(2 * self::SUBJECTS, $sequence, $operation);
            $firsts = array_filter($sequence, static fn(mixed $_, int $index): bool => $index % 2 === 0, ARRAY_FILTER_USE_BOTH);
            $withFirst = count(array_filter($firsts));

            self::assertSame(self::SUBJECTS / 2, $withFirst, 'Half of the pairs time the with-code cohort first for ' . $operation . '.');
        }
    }

    private function swallow(Closure $call): void
    {
        try {
            $call();
        } catch (Throwable) {
        }
    }

    /** F11-R1-01 witnesses: an unexpected failure or a wrong outcome in a timed call is never silently timed. */
    public function testAnUnexpectedErrorOrOutcomeInATimedCallAbortsTheSample(): void
    {
        $cases = [
            'an infrastructure error in verify' => function (string $operation, bool $withCode, Closure $call): mixed {
                if ($operation !== 'verify') {
                    return $call();
                }

                $this->swallow($call); // the real refusal happened and was charged, so only the outcome is wrong

                throw new VerificationInfrastructureException('the database went away');
            },
            'a verify that succeeds' => function (string $operation, bool $withCode, Closure $call): mixed {
                if ($operation !== 'verify') {
                    return $call();
                }

                $this->swallow($call);

                return null; // the call is reported as a success
            },
            'an inspect that fails' => static function (string $operation, bool $withCode, Closure $call): mixed {
                return $operation === 'inspect' ? throw new RuntimeException('boom') : $call();
            },
            'an inspect that returns nothing useful' => static function (string $operation, bool $withCode, Closure $call): mixed {
                return $operation === 'inspect' ? new FlowViewDTO([], false, null) : $call();
            },
        ];

        foreach ($cases as $name => $around) {
            $aborted = false;

            try {
                $this->sample($around);
            } catch (UnexpectedValueException) {
                $aborted = true;
            }

            self::assertTrue($aborted, $name . ' must abort the sample instead of contributing a latency.');
            $this->tearDown();
            $this->setUp();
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
        self::assertInstanceOf(StartedDTO::class, $a);
        self::assertInstanceOf(StartedDTO::class, $b);
        $c = $service->startFlow($this->actor('prepared'), $this->reset());
        self::assertInstanceOf(StartedDTO::class, $c);
        $wrong = $this->wrong($service->materialize($a->flowId)->reveal());
        $service->prepareWithoutCode($c->flowId);

        $counts = [];

        foreach (['with' => $a->flowId, 'without' => $b->flowId, 'prepared' => $c->flowId] as $who => $flow) {
            $before = $counting->statements;
            $this->thrown(fn() => $service->verify($this->actor($who), $this->reset(), $wrong, $flow));
            $counts[$who] = $counting->statements - $before;
        }

        self::assertSame($counts['with'], $counts['prepared'], 'The two paths must cost the same statements: ' . json_encode($counts));
        self::assertSame($counts['with'], $counts['without'], 'The two paths must cost the same statements: ' . json_encode($counts));
    }

    /** The statistic must be able to fail: it is the gate's own `violations()` that is asked, on known distributions. */
    public function testTheComparisonDetectsARealTimingDifference(): void
    {
        $fast = array_fill(0, 100, 900.0);
        $slow = array_fill(0, 100, 2900.0);

        $found = self::violations('witness', $fast, $slow);

        self::assertCount(2, $found, 'Both the median and the 90th percentile must be flagged for a two-millisecond asymmetry.');
        self::assertSame([], self::violations('witness', $fast, $fast), 'Identical distributions are comparable.');
        self::assertSame([], self::violations('witness', array_fill(0, 100, 900.0), array_fill(0, 100, 1100.0)), 'A difference inside the tolerance is not a violation.');
    }

    /** @param list<float> $values */
    private static function percentile(array $values, int $p): float
    {
        sort($values);

        return $values[(int) min(count($values) - 1, floor(count($values) * $p / 100))];
    }
}
