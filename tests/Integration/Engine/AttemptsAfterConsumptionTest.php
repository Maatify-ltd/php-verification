<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\FlowExhaustedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\ReleaseNotAllowedException;
use Maatify\Verification\Exception\VerificationAttemptsExhaustedException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\RecordingKeys;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\IssuedCode;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Eligibility neutrality after a success (DEC-008). Two flows of a neutral policy are used in lockstep: one was
 * prepared with a code, the other without one. One session proves the code of the first, and submits the same
 * attempt in vain to the second; what every other session can read, be refused with or start afterwards must be the
 * same for both, while the used secret is never accepted again.
 */
final class AttemptsAfterConsumptionTest extends RaceTestCase
{
    private const string WITH = 'with';
    private const string WITHOUT = 'without';
    private const int LIMIT = 5;

    /** @var array<string, FlowId> The flow each subject's sessions hold. */
    private array $flows = [];
    private IssuedCode $issued;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->neutral();
    }

    private function neutral(int $budget = 50, ?\Maatify\Verification\Contract\HashKeyProviderInterface $keys = null, ?InMemoryReadCache $cache = null): CoreVerificationService
    {
        return $this->build([Policies::email(), Policies::reset(maxAttempts: self::LIMIT, budget: $budget)], keys: $keys, cache: $cache);
    }

    /** Starts and prepares one flow per subject; only the first one's has a code. */
    private function prepareBoth(): void
    {
        foreach ([self::WITH, self::WITHOUT] as $who) {
            $started = $this->service->startFlow($this->actor($who), $this->reset());
            self::assertInstanceOf(StartedDTO::class, $started);
            $this->flows[$who] = $started->flowId;
        }

        $this->issued = $this->service->materialize($this->flows[self::WITH]);
        $this->service->prepareWithoutCode($this->flows[self::WITHOUT]);
    }

    /**
     * Runs one operation for both subjects and returns what each one's caller sees.
     *
     * @param callable(ActorKey, FlowId): mixed $do
     *
     * @return array{string, string}
     */
    private function both(callable $do): array
    {
        $seen = [];

        foreach ([self::WITH, self::WITHOUT] as $who) {
            try {
                $seen[] = get_debug_type($do($this->actor($who), $this->flows[$who]));
            } catch (Throwable $exception) {
                $seen[] = $exception::class . ': ' . $exception->getMessage() . ($exception instanceof VerificationBudgetExhaustedException ? ' ' . $exception->retryAfterSeconds : '');
            }
        }

        return [$seen[0], $seen[1]];
    }

    /** @return \Closure(ActorKey, FlowId): void */
    private function prepareAgain(): \Closure
    {
        return function (ActorKey $actor, FlowId $flow): void {
            $this->service->prepareWithoutCode($flow);
        };
    }

    /**
     * @param callable(ActorKey, FlowId): mixed $do
     * @param non-empty-string|null $expected
     */
    private function same(callable $do, string $step, ?string $expected = null): void
    {
        [$with, $without] = $this->both($do);
        self::assertSame($without, $with, $step);

        if ($expected !== null) {
            self::assertStringStartsWith($expected, $with, $step);
        }
    }

    /** What every session can read about a subject, its flow id reduced to whether it is the one the sessions hold. */
    private function reads(string $who): string
    {
        $actor = $this->actor($who);
        $own = fn(?FlowId $id): string => $id === null ? 'none' : ($id->value === $this->flows[$who]->value ? 'own' : 'other');
        $latest = $this->service->latestFlow($actor, $this->reset());
        $parts = [$latest === null ? 'none' : sprintf('latest %s left=%d live=%d exhausted=%d %s', $own($latest->flowId), $latest->flowAttemptsRemaining, (int) $latest->live, (int) $latest->exhausted, $latest->expiresAt->format('H:i:s'))];

        foreach (ReadConsistencyEnum::cases() as $consistency) {
            $view = $this->service->inspect($actor, $this->reset(), $consistency);
            $live = array_map(static fn(\Maatify\Verification\DTO\LiveFlowDTO $f): string => $own($f->flowId) . ' left=' . $f->flowAttemptsRemaining . ' ' . $f->expiresAt->format('H:i:s'), $view->liveFlows);
            $parts[] = $consistency->name . ' [' . implode(',', $live) . '] budget=' . (int) $view->exhausted . ' next=' . ($view->nextStartAllowedAt?->format('H:i:s') ?? 'now');
        }

        return implode(' | ', $parts);
    }

    private function sameReads(string $step, ?int $left = null): void
    {
        $with = $this->reads(self::WITH);
        self::assertSame($this->reads(self::WITHOUT), $with, $step);

        if ($left !== null) {
            self::assertStringContainsString('left=' . $left . ' ', $with, $step);
        }
    }

    private function sameStart(string $step, IssueModeEnum $mode, string $expected): void
    {
        $seen = [];
        $own = static fn(?FlowId $id, int $held): string => $id === null ? 'none' : ($id->value === $held ? 'own' : 'other');

        foreach ([self::WITH, self::WITHOUT] as $who) {
            $held = $this->flows[$who]->value;
            $outcome = $this->service->startFlow($this->actor($who), $this->reset(), $mode);
            $seen[] = match (true) {
                $outcome instanceof CooldownActiveDTO => 'cooldown ' . $outcome->retryAfterSeconds . ' ' . $own($outcome->currentFlowId, $held),
                $outcome instanceof AlreadyActiveDTO => 'active ' . $own($outcome->currentFlowId, $held),
                default => 'started',
            };

            if ($outcome instanceof StartedDTO) {
                $this->flows[$who] = $outcome->flowId;
            }
        }

        self::assertSame([$expected, $expected], $seen, $step);
    }

    /**
     * One wrong attempt from the first session on both flows.
     *
     * @param non-empty-string|null $expected
     */
    private function sameWrong(string $step, ?string $expected = null, bool $explicit = true): void
    {
        $wrong = $this->wrong($this->issued->reveal());
        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->verify($a, $this->reset(), $wrong, $explicit ? $f : null), $step, $expected);
    }

    /** The second session submits the issued code to both flows: a proof for one, one more wrong attempt for the other. */
    private function prove(bool $explicit = true): void
    {
        $code = $this->issued->reveal();
        [$with, $without] = $this->both(fn(ActorKey $a, FlowId $f): mixed => $this->service->verify($a, $this->reset(), $code, $explicit ? $f : null));
        self::assertSame(\Maatify\Verification\DTO\VerificationSuccessDTO::class, $with);
        self::assertStringStartsWith(InvalidVerificationCodeException::class, $without);
    }

    /** @return iterable<string, array{bool}> */
    public static function selection(): iterable
    {
        yield 'by the flow id' => [true];
        yield 'by the scope\'s live flow' => [false];
    }

    /** The witness of the two sessions: the first one keeps guessing after the second one succeeded. */
    #[DataProvider('selection')]
    public function testAnotherSessionCountsDownToTheLimitWhetherOrNotTheCodeWasUsed(bool $explicit): void
    {
        $this->prepareBoth();
        $this->sameWrong('first wrong attempt', InvalidVerificationCodeException::class, $explicit);
        $this->sameReads('one attempt used', 4);
        $this->prove($explicit);
        $this->sameReads('after the success', 3);

        foreach ([2, 1, 0] as $left) {
            $this->sameWrong('wrong attempt leaving ' . $left, InvalidVerificationCodeException::class, $explicit);
            $this->sameReads('leaving ' . $left, $left);
        }

        // With the id the exhausted flow is still named; without it the scope has no live flow any more.
        $this->sameWrong('past the limit', $explicit ? VerificationAttemptsExhaustedException::class : InvalidVerificationCodeException::class, $explicit);
        $this->sameReads('past the limit', 0);
        self::assertSame(FlowStateEnum::Exhausted, $this->stateOf($this->flows[self::WITH]));
    }

    public function testTheLastAttemptMaySucceedOnceAndEndsTheFlowLikeAWrongOne(): void
    {
        $this->prepareBoth();

        for ($n = 1; $n < self::LIMIT; ++$n) {
            $this->sameWrong('wrong attempt ' . $n);
        }

        $this->sameReads('one attempt left', 1);
        $this->prove();
        $this->sameReads('the limit is reached', 0);
        $code = $this->issued->reveal();
        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->verify($a, $this->reset(), $code, $f), 'the code again', VerificationAttemptsExhaustedException::class);
        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->materialize($f), 'materialize', FlowExhaustedException::class);
        $this->same($this->prepareAgain(), 'prepare', FlowExhaustedException::class);
        $this->sameStart('cooldown', IssueModeEnum::ReplaceActive, 'cooldown 60 none');
    }

    /** The used secret opens nothing again, by any operation, while its flow still counts attempts. */
    public function testTheUsedSecretIsNeverAcceptedReservedPreparedOrReleasedAgain(): void
    {
        $this->prepareBoth();
        $this->prove();
        $code = $this->issued->reveal();

        foreach ([[ConsumeModeEnum::ImmediateConsume, true], [ConsumeModeEnum::TransactionalConsume, true], [ConsumeModeEnum::ImmediateConsume, false]] as $n => [$mode, $explicit]) {
            $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->verify($a, $this->reset(), $code, $explicit ? $f : null, $mode), 'reuse ' . $n, InvalidVerificationCodeException::class);
            $this->sameReads('reuse ' . $n, 3 - $n);
        }

        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->materialize($f), 'materialize', FlowAlreadyMaterializedException::class);
        $this->same($this->prepareAgain(), 'prepare', FlowAlreadyMaterializedException::class);
        self::assertSame(ReleaseNotAllowedException::class, $this->thrown(fn() => $this->service->releaseIssuance($this->issued)));
        $this->sameReads('the refused commands change nothing', 1);
    }

    public function testTwoConcurrentCorrectAttemptsSucceedOnceAndCountTwice(): void
    {
        for ($round = 1; $round <= 6; ++$round) {
            $id = 'race' . $round;
            $started = $this->service->startFlow($this->actor($id), $this->reset());
            self::assertInstanceOf(StartedDTO::class, $started);
            $code = $this->service->materialize($started->flowId)->reveal();
            $job = ['op' => 'verify', 'actor' => $id, 'purpose' => 'password_reset', 'code' => $code];
            $explicit = $job + ['flow' => $started->flowId->value];

            $tally = $this->tally($this->race([$explicit, $round % 2 === 0 ? $job : $explicit]));

            self::assertSame([InvalidVerificationCodeException::class => 1, 'verified' => 1], $tally);
            self::assertSame(self::LIMIT - 2, $this->service->latestFlow($this->actor($id), $this->reset())?->flowAttemptsRemaining);
            self::assertSame(1, $this->failures($id), 'Only the refused attempt is a failure.');
        }
    }

    /** Reading and starting agree, inside the cooldown and after it, and never tell by a flow id or its absence. */
    public function testReadingAndStartingAreTheSameInsideTheCooldownAndAfterIt(): void
    {
        $this->prepareBoth();
        $this->clock->advance('+10 seconds');
        $this->prove();
        $this->sameReads('inside the cooldown', 4);
        $this->sameStart('inside the cooldown', IssueModeEnum::ReplaceActive, 'cooldown 50 own');
        $this->sameStart('inside the cooldown', IssueModeEnum::OnlyIfNoActive, 'cooldown 50 own');
        $this->clock->advance('+51 seconds');
        $this->sameReads('after the cooldown', 4);
        $this->sameStart('after the cooldown', IssueModeEnum::OnlyIfNoActive, 'active own');
        $old = $this->flows;
        $this->sameStart('after the cooldown', IssueModeEnum::ReplaceActive, 'started');
        $this->sameReads('the replacement has all of its attempts', self::LIMIT);

        // The replaced flow and its secret: refused alike, and nothing moves to the replacement.
        $code = $this->issued->reveal();
        $this->same(fn(ActorKey $a): mixed => $this->service->verify($a, $this->reset(), $code, $old[$a->id]), 'the replaced flow', InvalidVerificationCodeException::class);
        $this->same(fn(ActorKey $a): mixed => $this->service->materialize($old[$a->id]), 'materialize the replaced flow');
        $this->sameReads('after using the replaced flow', self::LIMIT);
        self::assertSame(FlowStateEnum::Superseded, $this->stateOf($old[self::WITH]));

        $this->service->materialize($this->flows[self::WITH]);
        $this->service->prepareWithoutCode($this->flows[self::WITHOUT]);
        $this->same(fn(ActorKey $a): mixed => $this->service->verify($a, $this->reset(), $code), 'the old secret on the new flow', InvalidVerificationCodeException::class);
        $this->sameReads('the attempt belongs to the new flow', self::LIMIT - 1);
    }

    public function testExpiryIsTheSame(): void
    {
        $this->prepareBoth();
        $this->prove();
        $this->clock->advance('+600 seconds');
        $this->sameReads('expired', 4);
        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->materialize($f), 'materialize before the expiry is recorded', FlowAlreadyMaterializedException::class);
        $this->sameWrong('expired', \Maatify\Verification\Exception\VerificationCodeExpiredException::class);
        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->materialize($f), 'materialize after it is recorded', \Maatify\Verification\Exception\ReservationExpiredException::class);
        $this->sameReads('recorded', 4);
        $this->sameStart('after expiry', IssueModeEnum::OnlyIfNoActive, 'started');
    }

    public function testInvalidationAndTheReplacementAfterItAreTheSame(): void
    {
        $this->prepareBoth();
        $this->prove();
        $counts = array_map(fn(string $who): int => $this->service->invalidateAllFor($this->actor($who), $this->reset())->flowsInvalidated, [self::WITH, self::WITHOUT]);
        self::assertSame([1, 1], $counts);
        $this->sameReads('invalidated', 4);
        $this->sameWrong('invalidated', InvalidVerificationCodeException::class);
        $this->sameReads('an ended flow counts no more', 4);
        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->materialize($f), 'materialize', \Maatify\Verification\Exception\FlowInvalidatedException::class);
        $this->sameStart('inside the cooldown', IssueModeEnum::ReplaceActive, 'cooldown 60 none');
        $this->clock->advance('+61 seconds');
        $this->sameStart('replacement', IssueModeEnum::ReplaceActive, 'started');
        $this->sameReads('replacement', self::LIMIT);
    }

    /** The key version stored at preparation is asked for as long as the flow counts, for both alike. */
    public function testARotatedOrMissingKeyIsTheSameAfterTheSuccess(): void
    {
        $this->prepareBoth();
        $this->prove();
        $both = new StaticKeys([1 => str_repeat('k', 32), 2 => str_repeat('n', 32)], 2);
        $wrong = $this->wrong($this->issued->reveal());
        $asked = [];

        foreach ([self::WITH, self::WITHOUT] as $who) {
            $keys = new RecordingKeys($both);
            $rotated = $this->neutral(keys: $keys);
            self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $rotated->verify($this->actor($who), $this->reset(), $wrong, $this->flows[$who])));
            $asked[] = $keys->requests;
        }

        self::assertSame($asked[1], $asked[0]);
        self::assertContains('key 1', $asked[0]);
        $this->sameReads('rotated', 3);

        $this->service = $this->neutral(keys: new StaticKeys([2 => str_repeat('n', 32)], 2));
        $this->sameWrong('the stored version is gone', VerificationKeyUnavailableException::class);
        $this->sameReads('nothing was charged', 3);
    }

    public function testTheCachedReadIsTheSame(): void
    {
        $this->service = $this->neutral(cache: new InMemoryReadCache($this->clock));
        $this->prepareBoth();
        $this->sameReads('cached before', self::LIMIT);
        $this->prove();
        $this->sameReads('after the success', 4);
        $this->sameWrong('wrong');
        $this->sameReads('after a wrong attempt', 3);
    }

    /** A success is counted once on the flow and is no failure of the scope; the approved budget reset stays. */
    public function testTheSuccessIsAnAttemptOfTheFlowAndNotAFailureOfTheScope(): void
    {
        $this->prepareBoth();
        $this->sameWrong('wrong');
        $this->sameWrong('wrong');
        self::assertSame(2, $this->failures(self::WITH));
        $this->prove();
        self::assertSame(0, $this->failures(self::WITH));
        self::assertSame(2, $this->intCol($this->scopeRow(self::WITH, 'password_reset'), 'failure_total'), 'No failure was recorded.');
        self::assertSame(3, $this->intCol($this->flowRow($this->flows[self::WITH]), 'flow_attempts'));
        $this->sameWrong('wrong');
        self::assertSame(1, $this->failures(self::WITH));
    }

    /**
     * The limit DEC-008 records: a success resets the scope's budget (D19, design 3.7) and a wrong attempt adds to
     * it, so where the wrong attempt is the one that uses the budget up, the two subjects part until the window ends.
     * The flow's own attempts still agree at that moment, and the refused side gets no further guess.
     */
    public function testAtTheEdgeOfTheBudgetTheApprovedResetIsStillVisible(): void
    {
        $this->service = $this->neutral(budget: self::LIMIT);
        $this->oneFailureBeforeTheBudgetEnds();
        $this->prove();

        foreach ([[self::WITH, false], [self::WITHOUT, true]] as [$who, $exhausted]) {
            self::assertSame(self::LIMIT - 2, $this->service->latestFlow($this->actor($who), $this->reset())?->flowAttemptsRemaining);
            self::assertSame($exhausted, $this->service->inspect($this->actor($who), $this->reset())->exhausted);
        }

        $wrong = $this->wrong($this->issued->reveal());
        $attempt = fn(ActorKey $a, FlowId $f): mixed => $this->service->verify($a, $this->reset(), $wrong, $f);
        [$with, $without] = $this->both($attempt);
        self::assertStringStartsWith(InvalidVerificationCodeException::class, $with);
        self::assertStringStartsWith(VerificationBudgetExhaustedException::class, $without);
        self::assertSame(self::LIMIT - 2, $this->service->latestFlow($this->actor(self::WITHOUT), $this->reset())?->flowAttemptsRemaining, 'A refused attempt is not charged.');

        // A replacement inside the window starts for both, and the scope that is out of budget stays refused on it.
        $this->clock->advance('+61 seconds');
        $this->sameStart('replacement', IssueModeEnum::ReplaceActive, 'started');
        [$with, $without] = $this->both($attempt);
        self::assertStringStartsWith(InvalidVerificationCodeException::class, $with);
        self::assertStringStartsWith(VerificationBudgetExhaustedException::class, $without);

        $this->clock->advance('+3601 seconds');
        $this->sameStart('the window ended', IssueModeEnum::ReplaceActive, 'started');
        $this->sameWrong('the window ended', InvalidVerificationCodeException::class);
        $this->sameReads('the window ended', self::LIMIT - 1);
    }

    /** Leaves both scopes one failure before the end of a budget of `LIMIT`, on a fresh flow with attempts left. */
    private function oneFailureBeforeTheBudgetEnds(): void
    {
        $this->prepareBoth();

        for ($n = 0; $n < self::LIMIT - 2; ++$n) {
            $this->sameWrong('first flow');
        }

        $this->clock->advance('+61 seconds');
        $this->prepareBoth();
        $this->sameWrong('second flow');
        $this->sameReads('one failure left', self::LIMIT - 1);
    }

    /** Outside a neutral policy an immediate consumption still ends the flow and costs it nothing. */
    public function testAnotherPolicyStillEndsTheFlowOnSuccess(): void
    {
        $issued = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $issued->reveal(), $issued->flowId);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), '000000', $issued->flowId)));
        self::assertSame(0, $this->intCol($this->flowRow($issued->flowId), 'flow_attempts'));
        self::assertSame([], $this->service->inspect($this->actor(), $this->email())->liveFlows);
    }

    /** A reservation keeps its own contract under a neutral policy too: it is not counted and ends the flow. */
    public function testAReservationOfANeutralPolicyKeepsItsContract(): void
    {
        $this->prepareBoth();
        $reservation = $this->service->verify($this->actor(self::WITH), $this->reset(), $this->issued->reveal(), null, ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertNotNull($reservation);
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($this->issued->flowId));
        $this->pdo->beginTransaction();
        $this->service->finalizeConsumption($reservation);
        $this->pdo->commit();
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($this->issued->flowId));
        self::assertSame(0, $this->intCol($this->flowRow($this->issued->flowId), 'flow_attempts'));
    }

    /** The failures counted in the scope's running window. */
    private function failures(string $who): int
    {
        $row = $this->scopeRow($who, 'password_reset');

        return $this->intCol($row, 'failure_total') - $this->intCol($row, 'failure_base');
    }
}
