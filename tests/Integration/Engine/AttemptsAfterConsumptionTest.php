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
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\ValueObject\VerificationPurpose;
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
            self::assertSame(2, $this->charged($id), 'Each of the two attempts is charged to the budget once.');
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

        // A value that cannot be the new code: the generator may repeat the old digits for the new flow.
        $wrong = $this->wrong($this->service->materialize($this->flows[self::WITH])->reveal());
        $this->service->prepareWithoutCode($this->flows[self::WITHOUT]);
        $this->same(fn(ActorKey $a): mixed => $this->service->verify($a, $this->reset(), $wrong), 'a wrong code without a flow id', InvalidVerificationCodeException::class);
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

    /** A success is charged once to the flow and once to the scope's budget, and neither resets nor restarts it. */
    public function testTheSuccessIsChargedOnceToTheFlowAndOnceToTheBudget(): void
    {
        $this->prepareBoth();
        $this->sameWrong('wrong');
        $this->sameWrong('wrong');
        $window = $this->scopeRow(self::WITH, 'password_reset')['failure_window_started_at'];
        $this->clock->advance('+10 seconds');
        $this->prove();
        $this->sameBudget('after the success', 3);
        self::assertSame($window, $this->scopeRow(self::WITH, 'password_reset')['failure_window_started_at'], 'The running window goes on.');
        self::assertSame(3, $this->intCol($this->flowRow($this->flows[self::WITH]), 'flow_attempts'));
        $this->sameWrong('wrong');
        $this->sameBudget('after a wrong attempt', 4);
    }

    /** The success may take the last unit; from then on both are refused alike, until the window ends and not before. */
    public function testTheLastUnitOfTheBudgetMaySucceedAndEndsItForBothAlike(): void
    {
        $this->service = $this->neutral(budget: self::LIMIT);
        $this->oneUnitBeforeTheBudgetEnds();
        $this->clock->advance('+9 seconds');
        $this->prove();
        $this->sameReads('the budget is used up', self::LIMIT - 2);
        self::assertTrue($this->service->inspect($this->actor(self::WITH), $this->reset())->exhausted);

        // The window started with the first attempt, 70 seconds ago.
        $this->sameWrong('refused', VerificationBudgetExhaustedException::class);
        $this->sameWaits(3530);
        $this->sameReads('a refused attempt is not charged', self::LIMIT - 2);
        $this->sameBudget('a refused attempt is not charged', self::LIMIT);

        $this->clock->advance('+61 seconds');
        $this->sameStart('replacement', IssueModeEnum::ReplaceActive, 'started');
        $this->sameWrong('the replacement is refused too', VerificationBudgetExhaustedException::class);
        $this->sameWaits(3469);
        $this->sameReads('replacement', self::LIMIT);

        $this->clock->advance('+3468 seconds');
        $this->sameWaits(1);
        $this->clock->advance('+1 second');
        $this->sameReads('the window ended');
        self::assertFalse($this->service->inspect($this->actor(self::WITH), $this->reset())->exhausted);
        $this->sameStart('the window ended', IssueModeEnum::ReplaceActive, 'started');
        $this->sameWrong('the window ended', InvalidVerificationCodeException::class);
        $this->sameReads('the window ended', self::LIMIT - 1);
        $this->sameBudget('a new window', 1);
    }

    public function testASuccessThatIsTheFirstAttemptStartsTheWindow(): void
    {
        $this->service = $this->neutral(budget: self::LIMIT);
        $this->prepareBoth();
        $this->prove();
        $this->sameBudget('the window started', 1);
        $this->clock->advance('+30 seconds');

        for ($n = 1; $n < self::LIMIT; ++$n) {
            $this->sameWrong('wrong ' . $n, InvalidVerificationCodeException::class);
        }

        $this->sameWaits(3570);
        $this->sameReads('the budget is used up', 0);
    }

    /** One unit is left for two correct attempts at once: one succeeds, the other is refused without a charge. */
    public function testTwoConcurrentCorrectAttemptsShareTheLastUnit(): void
    {
        $this->service = $this->neutral(budget: self::LIMIT);
        $this->oneUnitBeforeTheBudgetEnds();
        $job = ['op' => 'verify', 'actor' => self::WITH, 'purpose' => 'password_reset', 'clock' => $this->clock->now()->format('Y-m-d H:i:s'), 'code' => $this->issued->reveal(), 'flow' => $this->flows[self::WITH]->value];

        self::assertSame([VerificationBudgetExhaustedException::class => 1, 'verified' => 1], $this->tally($this->race([$job, $job])));
        self::assertSame(self::LIMIT, $this->charged(self::WITH));
        self::assertSame(self::LIMIT - 2, $this->service->latestFlow($this->actor(self::WITH), $this->reset())?->flowAttemptsRemaining);
    }

    /** A key fault of the correct attempt charges nothing and uses nothing up: the code still proves the flow later. */
    public function testAKeyFaultOfTheCorrectAttemptChargesNothing(): void
    {
        $this->prepareBoth();
        $this->sameWrong('wrong');
        $working = $this->service;
        $this->service = $this->neutral(keys: new StaticKeys([2 => str_repeat('n', 32)], 2));
        $code = $this->issued->reveal();
        $this->same(fn(ActorKey $a, FlowId $f): mixed => $this->service->verify($a, $this->reset(), $code, $f), 'no key', VerificationKeyUnavailableException::class);
        $this->sameReads('no key', self::LIMIT - 1);
        $this->sameBudget('no key', 1);
        $this->service = $working;
        $this->prove();
        $this->sameBudget('the key is back', 2);
    }

    /** Leaves both scopes one unit before the end of a budget of `LIMIT`, on a fresh flow with attempts left. */
    private function oneUnitBeforeTheBudgetEnds(): void
    {
        $this->prepareBoth();

        for ($n = 0; $n < self::LIMIT - 2; ++$n) {
            $this->sameWrong('first flow');
        }

        $this->clock->advance('+61 seconds');
        $this->prepareBoth();
        $this->sameWrong('second flow');
        $this->sameReads('one unit left', self::LIMIT - 1);
    }

    /** Outside a neutral policy an immediate consumption still ends the flow, costs it nothing and resets the budget. */
    public function testAnotherPolicyStillEndsTheFlowAndResetsTheBudgetOnSuccess(): void
    {
        $issued = $this->issued();
        $wrong = $this->wrong($issued->reveal());
        $attempt = fn() => $this->service->verify($this->actor(), $this->email(), $wrong, $issued->flowId);
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown($attempt));
        self::assertSame(1, $this->charged('42', 'email_verification'));
        $this->service->verify($this->actor(), $this->email(), $issued->reveal(), $issued->flowId);
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
        self::assertSame(0, $this->charged('42', 'email_verification'));
        self::assertNull($this->scopeRow()['failure_window_started_at']);
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown($attempt));
        self::assertSame(1, $this->intCol($this->flowRow($issued->flowId), 'flow_attempts'), 'Neither the success nor what follows it costs the flow an attempt.');
        self::assertSame([], $this->service->inspect($this->actor(), $this->email())->liveFlows);
    }

    /** @return iterable<string, array{string}> */
    public static function purposes(): iterable
    {
        yield 'a neutral policy' => ['password_reset'];
        yield 'another policy' => ['email_verification'];
    }

    /** A reservation keeps its contract under both: no charge, a release that restores, and a reset after the finalization. */
    #[DataProvider('purposes')]
    public function testAReservationKeepsItsContract(string $name): void
    {
        $purpose = new VerificationPurpose($name);
        $actor = $this->actor();
        $started = $this->service->startFlow($actor, $purpose);
        self::assertInstanceOf(StartedDTO::class, $started);
        $code = $this->service->materialize($started->flowId)->reveal();
        $wrong = fn() => $this->service->verify($actor, $purpose, $this->wrong($code), $started->flowId);
        $reserve = function () use ($actor, $purpose, $code): ConsumeReservation {
            $reservation = $this->service->verify($actor, $purpose, $code, null, ConsumeModeEnum::TransactionalConsume)->reservation;
            self::assertNotNull($reservation);

            return $reservation;
        };
        $state = fn(): array => [$this->stateOf($started->flowId), $this->intCol($this->flowRow($started->flowId), 'flow_attempts'), $this->charged('42', $name)];
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown($wrong));

        $reservation = $reserve();
        self::assertSame([FlowStateEnum::Consuming, 1, 1], $state());
        $this->pdo->beginTransaction();
        $this->service->finalizeConsumption($reservation);
        $this->pdo->rollBack();
        self::assertTrue($this->service->releaseConsumption($reservation));
        self::assertSame([FlowStateEnum::Active, 1, 1], $state());

        $reservation = $reserve();
        $this->pdo->beginTransaction();
        $this->service->finalizeConsumption($reservation);
        $this->pdo->commit();
        self::assertSame([FlowStateEnum::Consumed, 1, 1], $state(), 'The reset is pending.');
        self::assertSame(InvalidVerificationCodeException::class, $this->thrown($wrong));
        self::assertSame([FlowStateEnum::Consumed, 1, 1], $state(), 'The reset was applied before the new failure was charged.');
        self::assertSame(2, $this->intCol($this->scopeRow('42', $name), 'failure_total'));
    }

    /** What both scopes have used of the budget in the running window, and when the window started. */
    private function sameBudget(string $step, int $charged): void
    {
        foreach ([self::WITH, self::WITHOUT] as $who) {
            self::assertSame($charged, $this->charged($who), $step);
        }

        self::assertSame($this->scopeRow(self::WITHOUT, 'password_reset')['failure_window_started_at'], $this->scopeRow(self::WITH, 'password_reset')['failure_window_started_at'], $step);
    }

    /** Both are refused for the budget and told the same wait. */
    private function sameWaits(int $seconds): void
    {
        [$with, $without] = $this->both(fn(ActorKey $a, FlowId $f): mixed => $this->service->verify($a, $this->reset(), 'no-code', $f));
        self::assertSame($without, $with);
        self::assertStringStartsWith(VerificationBudgetExhaustedException::class, $with);
        self::assertStringEndsWith(' ' . $seconds, $with);
    }

    /** The units of the budget charged in the scope's running window. */
    private function charged(string $who, string $purpose = 'password_reset'): int
    {
        $row = $this->scopeRow($who, $purpose);

        return $this->intCol($row, 'failure_total') - $this->intCol($row, 'failure_base');
    }
}
