<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use DateTimeImmutable;
use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\LatestFlowDTO;
use Maatify\Verification\DTO\StartOutcomeInterface;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Throwable;

/**
 * The eligibility-neutrality gate of design D15 (gate G7). One engine serves a subject whose account exists (its code
 * is materialized) and a subject whose account does not (the flow is prepared without a code, or in one run is never
 * prepared; it stays `open` and no code ever exists). The consumer
 * sees the same thing for both: every result and refusal, every view, the validity and the attempts, the cooldown
 * ladder and floor, the two counters, the effect of a failed delivery, and, with the cache off, on and broken, the
 * same again. The transcript of each subject is recorded step by step in lockstep and compared as a whole, with
 * identifiers and instants normalized (an instant is its offset in seconds from the start of the scenario).
 *
 * The timing half of the gate is {@see EligibilityTimingTest}.
 */
final class EligibilityNeutralityTest extends EngineTestCase
{
    private const string EXISTS = '101';
    private const string ABSENT = '102';

    private DateTimeImmutable $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = $this->clock->now();
    }

    /**
     * @return array{list<string>, list<string>}
     */
    private function scenario(?\Maatify\Verification\Contract\VerificationReadCacheInterface $cache, bool $prepareAbsent = true): array
    {
        $service = $this->build(cache: $cache);
        $exists = $this->actor(self::EXISTS);
        $absent = $this->actor(self::ABSENT);
        $purpose = $this->reset();
        $log = [self::EXISTS => [], self::ABSENT => []];
        /** @var array<int, FlowId|null> $flows */
        $flows = [(int) self::EXISTS => null, (int) self::ABSENT => null];

        $record = function (string $step, string $who, string $value) use (&$log): void {
            $log[$who][] = $step . ' => ' . $value;
        };
        $each = function (string $step, callable $do) use ($exists, $absent, $record): void {
            foreach ([self::EXISTS => $exists, self::ABSENT => $absent] as $who => $actor) {
                $record($step, (string) $who, $this->observe(fn() => $do($actor, (string) $who)));
            }
        };

        // 1. Start the flow for both. Neither has a code.
        $each('start', function (ActorKey $actor, string $who) use ($service, $purpose, &$flows): string {
            $outcome = $service->startFlow($actor, $purpose);
            $flows[(int) $who] = $outcome instanceof StartedDTO ? $outcome->flowId : null;

            return $this->describeStart($outcome);
        });

        // 2. The account exists for one subject only: its worker materializes the secret, and prepares the other flow
        // without one. The library never sees why.
        $issued = $service->materialize($flows[(int) self::EXISTS] ?? throw new \LogicException('No flow.'));
        $secret = $issued->reveal();

        if ($prepareAbsent) {
            $service->prepareWithoutCode($flows[(int) self::ABSENT] ?? throw new \LogicException('No flow.'));

            // A worker that runs twice, with either command, gets one answer for both.
            $again = static fn(callable $prepare): callable => static fn(ActorKey $a, string $who): mixed => $prepare($flows[(int) $who] ?? throw new \LogicException('No flow.'));
            $each('materialize again', $again($service->materialize(...)));
            $each('prepare without a code again', $again($service->prepareWithoutCode(...)));
        }

        $views = function (string $step) use ($each, $record, $service, $purpose): void {
            $each($step . ' inspect fresh', fn(ActorKey $a): string => $this->describeView($service->inspect($a, $purpose, ReadConsistencyEnum::Fresh)));
            $each($step . ' inspect cached', fn(ActorKey $a): string => $this->describeView($service->inspect($a, $purpose, ReadConsistencyEnum::Cached)));
            $each($step . ' latest flow', fn(ActorKey $a): string => $this->describeLatest($service->latestFlow($a, $purpose)));

            // Read outside observe(): a helper that fails is a broken test, never a value the two subjects share.
            foreach ([self::EXISTS, self::ABSENT] as $who) {
                $record($step . ' counters', $who, $this->counters($who));
            }
        };

        $views('after start');

        // 3. Wrong codes until the flow is exhausted, then what is left of the budget; refusals are observed, not hidden.
        $wrong = $this->wrong($secret);

        foreach ([1, 2, 3, 4] as $n) {
            $each('wrong #' . $n, fn(ActorKey $a, string $who) => $this->failure($service->verify(...), $a, $purpose, $wrong, $flows[(int) $who]));
            $views('after wrong #' . $n);
        }

        // 4. The ladder and the floor.
        $each('start again', fn(ActorKey $a): string => $this->describeStart($service->startFlow($a, $purpose)));
        $this->clock->advance('+61 seconds');
        $views('after 61 s');
        $each('start after cooldown', function (ActorKey $a, string $who) use ($service, $purpose, &$flows): string {
            $outcome = $service->startFlow($a, $purpose);
            $flows[(int) $who] = $outcome instanceof StartedDTO ? $outcome->flowId : $flows[(int) $who];

            return $this->describeStart($outcome);
        });
        $views('second flow');

        // 5. A delivery that failed changes nothing: release is refused for this policy and the transcript stays equal.
        $this->observe(fn() => $service->releaseIssuance($issued));
        $views('after release attempt');

        // 6. Expiry, then the same refusals.
        $this->clock->advance('+11 minutes');
        $each('verify expired', fn(ActorKey $a, string $who) => $this->failure($service->verify(...), $a, $purpose, $wrong, $flows[(int) $who]));
        $views('after expiry');
        $each('start after expiry', fn(ActorKey $a): string => $this->describeStart($service->startFlow($a, $purpose)));
        $views('end');

        return [$log[self::EXISTS], $log[self::ABSENT]];
    }

    public function testASubjectWithAnAccountAndOneWithoutAreIndistinguishableToTheConsumerWithTheCacheOff(): void
    {
        [$exists, $absent] = $this->scenario(null);

        self::assertSame($exists, $absent);
        self::assertGreaterThan(30, count($exists), 'The scenario is not trivially short.');
        $counters = array_filter($exists, static fn(string $line): bool => str_contains($line, ' counters => failures='));
        self::assertGreaterThan(8, count($counters), 'The counters are really read and compared.');
    }

    /** What the library returns stays the same for a flow that was never prepared; only the preparation work differs. */
    public function testAFlowThatWasNeverPreparedAlsoGivesTheSameTranscript(): void
    {
        [$exists, $absent] = $this->scenario(null, prepareAbsent: false);

        self::assertSame($exists, $absent);
    }

    public function testTheSameHoldsWithTheCacheOnAndWithAnExceptionThrowingCache(): void
    {
        [$offExists] = $this->scenario(null);
        $this->tearDown();
        $this->setUp();
        [$onExists, $onAbsent] = $this->scenario(new InMemoryReadCache($this->clock));
        $this->tearDown();
        $this->setUp();
        [$brokenExists, $brokenAbsent] = $this->scenario(new \Maatify\Verification\Tests\Support\BrokenReadCache());

        self::assertSame($onExists, $onAbsent, 'Cache on: the two subjects match.');
        self::assertSame($brokenExists, $brokenAbsent, 'Cache broken: the two subjects match.');
        self::assertSame($offExists, $onExists, 'Cache parity: on equals off.');
        self::assertSame($offExists, $brokenExists, 'Cache parity: broken equals off.');
    }

    /** The gate itself must be able to fail: a library that treated the two subjects differently is caught. */
    public function testTheGateCatchesAnEngineThatTreatsTheSubjectsDifferently(): void
    {
        [$exists, $absent] = $this->scenario(null);
        $at = array_key_first(array_filter($absent, static fn(string $line): bool => str_contains($line, 'attempts=')));
        self::assertNotNull($at, 'The transcript records attempts.');
        $tampered = $absent;
        $tampered[$at] = preg_replace('/attempts=\d+/', 'attempts=99', $tampered[$at]) ?? '';

        self::assertNotSame($exists, $tampered, 'Changing one observable of one subject makes the transcripts differ.');
    }

    private function observe(callable $operation): string
    {
        try {
            $result = $operation();

            return is_scalar($result) || $result === null ? (string) $result : get_debug_type($result);
        } catch (Throwable $exception) {
            return 'threw ' . $exception::class;
        }
    }

    private function failure(callable $verify, ActorKey $actor, \Maatify\Verification\ValueObject\VerificationPurpose $purpose, string $code, ?FlowId $flow): string
    {
        $verify($actor, $purpose, $code, $flow);

        return 'unexpected success';
    }

    private function describeStart(StartOutcomeInterface $outcome): string
    {
        return match (true) {
            $outcome instanceof StartedDTO => 'Started expires=+' . $this->offset($outcome->expiresAt),
            $outcome instanceof \Maatify\Verification\DTO\CooldownActiveDTO => 'CooldownActive retryAfter=' . $outcome->retryAfterSeconds,
            $outcome instanceof \Maatify\Verification\DTO\AlreadyActiveDTO => 'AlreadyActive',
            default => $outcome::class,
        };
    }

    private function describeView(FlowViewDTO $view): string
    {
        $flows = array_map(
            fn(\Maatify\Verification\DTO\LiveFlowDTO $flow): string => 'live(expires=+' . $this->offset($flow->expiresAt) . ',attempts=' . $flow->flowAttemptsRemaining . ')',
            $view->liveFlows,
        );

        return implode(',', $flows) . ' exhausted=' . ($view->exhausted ? 'y' : 'n') . ' next=' . ($view->nextStartAllowedAt === null ? 'now' : '+' . $this->offset($view->nextStartAllowedAt));
    }

    private function describeLatest(?LatestFlowDTO $flow): string
    {
        return $flow === null ? 'none' : sprintf(
            'latest(started=+%s,expires=+%s,attempts=%d,live=%s,exhausted=%s)',
            $this->offset($flow->startedAt),
            $this->offset($flow->expiresAt),
            $flow->flowAttemptsRemaining,
            $flow->live ? 'y' : 'n',
            $flow->exhausted ? 'y' : 'n',
        );
    }

    private function offset(DateTimeImmutable $at): string
    {
        return $at->format('U.u') === $this->t0->format('U.u') ? '0' : (string) round((float) $at->format('U.u') - (float) $this->t0->format('U.u'), 3);
    }

    /** What the consumer-visible tables say about a subject, with ids, secrets, the code reference and which live state it is left out. */
    private function counters(string $actorId): string
    {
        $scope = $this->rows('SELECT `id`, `failure_total`, `failure_base`, `failure_window_started_at` FROM `' . Tables::SCOPES . "` WHERE `actor_id` = '" . $actorId . "'");
        $parts = [];

        foreach ($scope as $row) {
            $window = $this->strCol($row, 'failure_window_started_at');
            $parts[] = 'failures=' . $this->intCol($row, 'failure_total') . '/' . $this->intCol($row, 'failure_base') . ' window=' . ($window === null ? 'none' : '+' . $this->offset(new DateTimeImmutable($window, new \DateTimeZone('UTC'))));
            $flows = $this->rows('SELECT `state`, `active_slot`, `created_at`, `expires_at`, `ended_at`, `flow_attempts`, `max_attempts`, `budget_mark` FROM `' . Tables::LEDGER . '` WHERE `scope_id` = ' . $this->intCol($row, 'id') . ' ORDER BY `id`');

            foreach ($flows as $flow) {
                $ended = $this->strCol($flow, 'ended_at');
                $state = (string) $this->strCol($flow, 'state');
                $parts[] = sprintf(
                    '[%s slot=%s created=+%s expires=+%s ended=%s attempts=%d/%d mark=%s]',
                    in_array($state, ['open', 'active'], true) ? 'live' : $state,
                    $flow['active_slot'] === null ? 'no' : 'yes',
                    $this->offset(new DateTimeImmutable((string) $this->strCol($flow, 'created_at'), new \DateTimeZone('UTC'))),
                    $this->offset(new DateTimeImmutable((string) $this->strCol($flow, 'expires_at'), new \DateTimeZone('UTC'))),
                    $ended === null ? 'none' : '+' . $this->offset(new DateTimeImmutable($ended, new \DateTimeZone('UTC'))),
                    $this->intCol($flow, 'flow_attempts'),
                    $this->intCol($flow, 'max_attempts'),
                    $flow['budget_mark'] === null ? 'none' : (string) $this->intCol($flow, 'budget_mark'),
                );
            }
        }

        return implode(' ', $parts);
    }
}
