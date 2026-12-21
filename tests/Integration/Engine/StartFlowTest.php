<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Engine\CoreVerificationService;
use Maatify\Verification\Enum\FlowState;
use Maatify\Verification\Enum\IssueMode;
use Maatify\Verification\Enum\TransactionOwnership;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Persistence\Tables;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\Result\AlreadyActive;
use Maatify\Verification\Result\CooldownActive;
use Maatify\Verification\Result\Started;
use Maatify\Verification\Result\StartOutcome;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;
use RuntimeException;

/**
 * `startFlow`: the first stage of issuing (design 3.2, 3.6).
 */
final class StartFlowTest extends EngineTestCase
{
    public function testItCreatesAnOpenFlowHoldingTheLiveSlotAndPointsTheScopeAtIt(): void
    {
        $outcome = $this->service->startFlow($this->actor(), $this->email());

        self::assertInstanceOf(Started::class, $outcome);
        self::assertSame('2026-06-01T10:10:00+00:00', $outcome->expiresAt->format('c'), 'The flow lives ttlSeconds from its start.');

        $row = $this->flowRow($outcome->flowId);
        self::assertSame('open', $row['state']);
        self::assertSame(1, $this->intCol($row, 'active_slot'));
        self::assertSame(0, $this->intCol($row, 'flow_attempts'));
        self::assertSame(3, $this->intCol($row, 'max_attempts'));
        self::assertNull($row['code_id'], 'No code exists before the second stage.');
        self::assertSame($outcome->flowId->value, $this->intCol($this->scopeRow(), 'latest_flow_id'));
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testASecondStartInsideTheCooldownIsRefusedWithItsExactWaitAndChangesNothing(): void
    {
        $first = $this->started();
        $this->clock->advance('+20 seconds');

        $outcome = $this->service->startFlow($this->actor(), $this->email());

        self::assertInstanceOf(CooldownActive::class, $outcome);
        self::assertSame(40, $outcome->retryAfterSeconds);
        self::assertSame($first->value, $outcome->currentFlowId?->value);
        self::assertSame(1, $this->countRows(Tables::LEDGER));
        self::assertSame(FlowState::Open, $this->stateOf($first), 'A refused start must not supersede the live flow.');
    }

    public function testAfterTheCooldownTheOldestLiveFlowIsSupersededAtOnce(): void
    {
        $first = $this->started();
        $this->clock->advance('+60 seconds');

        $outcome = $this->service->startFlow($this->actor(), $this->email());

        self::assertInstanceOf(Started::class, $outcome);
        self::assertNotSame($first->value, $outcome->flowId->value);
        self::assertSame(FlowState::Superseded, $this->stateOf($first));
        self::assertNull($this->flowRow($first)['active_slot']);
        self::assertNotNull($this->flowRow($first)['ended_at']);
        self::assertSame(FlowState::Open, $this->stateOf($outcome->flowId));
        self::assertSame($outcome->flowId->value, $this->intCol($this->scopeRow(), 'latest_flow_id'));
    }

    public function testOnlyIfNoActiveRefusesWhileAnyFlowIsLiveAndStartsOtherwise(): void
    {
        $first = $this->started();
        $this->clock->advance('+60 seconds');

        $refused = $this->service->startFlow($this->actor(), $this->email(), IssueMode::OnlyIfNoActive);

        self::assertInstanceOf(AlreadyActive::class, $refused);
        self::assertSame($first->value, $refused->currentFlowId?->value);
        self::assertSame(FlowState::Open, $this->stateOf($first), 'The live flow stays untouched.');
        self::assertSame(1, $this->countRows(Tables::LEDGER));

        $this->clock->advance('+11 minutes');

        self::assertInstanceOf(Started::class, $this->service->startFlow($this->actor(), $this->email(), IssueMode::OnlyIfNoActive));
        self::assertSame(FlowState::Expired, $this->stateOf($first), 'A flow past its life ends as expired and no longer counts as live.');
    }

    public function testAFlowThatExpiredIsEndedExpiredNotSuperseded(): void
    {
        $first = $this->started();
        $this->clock->advance('+11 minutes');

        self::assertInstanceOf(Started::class, $this->service->startFlow($this->actor(), $this->email()));

        self::assertSame(FlowState::Expired, $this->stateOf($first));
    }

    private function cooldownWait(StartOutcome $outcome): int
    {
        self::assertInstanceOf(CooldownActive::class, $outcome);

        return $outcome->retryAfterSeconds;
    }

    public function testTheCooldownLadderEscalatesAndHoldsAtItsLastStep(): void
    {
        $waits = [];

        self::assertInstanceOf(Started::class, $this->service->startFlow($this->actor(), $this->email()));

        for ($i = 0; $i < 5; ++$i) {
            $wait = $this->cooldownWait($this->service->startFlow($this->actor(), $this->email()));
            $waits[] = $wait;

            $this->clock->advance(sprintf('+%d seconds', $wait));
            self::assertInstanceOf(Started::class, $this->service->startFlow($this->actor(), $this->email()));
        }

        self::assertSame([60, 120, 300, 300, 300], $waits);
    }

    /**
     * The deadlock replay itself belongs to `php-persistence` (its own suite proves it); this package only chooses
     * the allowance, so what it owns is that the allowance reaches the runner and its bounds are enforced.
     */
    public function testTheDeadlockReplayAllowanceIsPassedOnAndItsBoundsAreEnforced(): void
    {
        foreach ([0, 2, 3] as $allowed) {
            new CoreVerificationService($this->pdo, new VerificationPolicyRegistry([Policies::email()]), StaticKeys::single(), $this->clock, null, null, $allowed);
        }

        foreach ([-1, 4] as $refused) {
            self::assertSame(
                InvalidTransactionConfigurationException::class,
                $this->thrown(fn() => new CoreVerificationService($this->pdo, new VerificationPolicyRegistry([Policies::email()]), StaticKeys::single(), $this->clock, null, null, $refused)),
                'An allowance outside 0 to 3 must be refused when the service is built.',
            );
        }
    }

    public function testAnUnregisteredPolicyFailsClosedAndWritesNothing(): void
    {
        self::assertSame(
            PolicyNotRegisteredException::class,
            $this->thrown(fn() => $this->service->startFlow($this->actor(), new VerificationPurpose('unknown_purpose'))),
        );
        self::assertSame(
            PolicyNotRegisteredException::class,
            $this->thrown(fn() => $this->service->startFlow($this->actor('42', 'operator'), $this->email())),
            'The policy key is the pair (actor type, purpose), not the purpose alone.',
        );
        self::assertSame(0, $this->countRows(Tables::SCOPES));
    }

    public function testLibraryOwnershipRefusesAnOpenTransactionAndConsumerOwnershipRequiresOne(): void
    {
        $this->pdo->beginTransaction();

        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->startFlow($this->actor(), $this->email())));
        $this->pdo->rollBack();

        self::assertSame(
            NoActiveTransactionException::class,
            $this->thrown(fn() => $this->service->startFlow($this->actor(), $this->email(), IssueMode::ReplaceActive, TransactionOwnership::Consumer)),
        );
        self::assertSame(0, $this->countRows(Tables::SCOPES), 'A refused call writes nothing.');
    }

    /**
     * D18 tests (1) and (2): with Consumer ownership the flow and its ledger entry commit or roll back with the
     * consumer's transaction, and the library neither begins nor commits.
     */
    public function testConsumerOwnershipJoinsTheConsumersTransactionAndRollsBackWithIt(): void
    {
        $this->pdo->beginTransaction();
        $outcome = $this->service->startFlow($this->actor(), $this->email(), IssueMode::ReplaceActive, TransactionOwnership::Consumer);

        self::assertInstanceOf(Started::class, $outcome);
        self::assertTrue($this->pdo->inTransaction(), 'The library must not commit the consumer\'s transaction.');

        $this->pdo->rollBack();

        self::assertSame(0, $this->countRows(Tables::LEDGER), 'The flow and its ledger entry vanish with the consumer\'s rollback.');
        self::assertSame(0, $this->countRows(Tables::SCOPES));

        // Nothing was consumed: the same start succeeds again at the same instant, with no cooldown.
        self::assertInstanceOf(Started::class, $this->service->startFlow($this->actor(), $this->email()));
    }

    public function testConsumerOwnershipCommitsWithTheConsumer(): void
    {
        $this->pdo->beginTransaction();
        $outcome = $this->service->startFlow($this->actor(), $this->email(), IssueMode::ReplaceActive, TransactionOwnership::Consumer);
        self::assertInstanceOf(Started::class, $outcome);
        $this->pdo->commit();

        self::assertSame(FlowState::Open, $this->stateOf($outcome->flowId));
    }

    public function testAReplacementThrottleIsCalledOnceBeforeTheTransactionAndIsNotRefunded(): void
    {
        $throttle = new class implements IssuanceThrottleInterface {
            public int $calls = 0;
            public ?bool $insideTransaction = null;
            public ?\PDO $pdo = null;

            public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
            {
                ++$this->calls;
                $this->insideTransaction = $this->pdo?->inTransaction();
            }
        };
        $throttle->pdo = $this->pdo;
        $service = $this->build(throttle: $throttle);

        self::assertInstanceOf(Started::class, $service->startFlow($this->actor(), $this->email()));
        self::assertSame(1, $throttle->calls);
        self::assertFalse($throttle->insideTransaction, 'A replacement throttle runs outside the replayable transaction.');

        self::assertInstanceOf(CooldownActive::class, $service->startFlow($this->actor(), $this->email()));
        self::assertSame(2, $throttle->calls, 'The attempt is consumed even though the cooldown then refused (design 3.2).');
    }

    public function testAReplacementThrottleRefusalStopsTheStartBeforeAnythingIsWritten(): void
    {
        $throttle = new class implements IssuanceThrottleInterface {
            public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
            {
                throw new VerificationRateLimitedException(77);
            }
        };

        try {
            $this->build(throttle: $throttle)->startFlow($this->actor(), $this->email());
            self::fail('The throttle refusal must reach the caller.');
        } catch (VerificationRateLimitedException $exception) {
            self::assertSame(77, $exception->retryAfterSeconds);
        }

        self::assertSame(0, $this->countRows(Tables::SCOPES));
    }

    /** A replacement throttle that cannot answer says so with a library exception; it reaches the caller as it is. */
    public function testAReplacementThrottleThatCannotAnswerFailsClosed(): void
    {
        $throttle = new class implements IssuanceThrottleInterface {
            public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
            {
                throw new VerificationInfrastructureException('backend down');
            }
        };

        self::assertSame(
            VerificationInfrastructureException::class,
            $this->thrown(fn() => $this->build(throttle: $throttle)->startFlow($this->actor(), $this->email())),
        );
        self::assertSame(0, $this->countRows(Tables::LEDGER));
    }

    /** D2: a failure the library cannot classify is not an outage; it still fails closed (nothing is written) but is not renamed. */
    public function testAReplacementThrottleThatBreaksWithAnotherThrowableFailsClosedAndIsNotRenamed(): void
    {
        $throttle = new class implements IssuanceThrottleInterface {
            public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
            {
                throw new RuntimeException('backend down');
            }
        };

        self::assertSame(
            RuntimeException::class,
            $this->thrown(fn() => $this->build(throttle: $throttle)->startFlow($this->actor(), $this->email())),
        );
        self::assertSame(0, $this->countRows(Tables::LEDGER));
    }

    /** The replacement's own classification is kept: the engine neither adds nor removes retryability, and holds its identity. */
    public function testAReplacementThrottleExceptionKeepsItsOwnClassificationAndIdentity(): void
    {
        foreach ([true, false] as $retryable) {
            $thrown = $retryable ? new VerificationInfrastructureException('busy') : VerificationInfrastructureException::permanent('misconfigured');
            $throttle = new class ($thrown) implements IssuanceThrottleInterface {
                public function __construct(private readonly \Throwable $failure) {}

                public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
                {
                    throw $this->failure;
                }
            };

            try {
                $this->build(throttle: $throttle)->startFlow($this->actor(), $this->email());
                self::fail('The replacement throttle fails closed.');
            } catch (VerificationInfrastructureException $caught) {
                self::assertSame($thrown, $caught, 'The same exception reaches the caller, not a wrapper.');
                self::assertSame($retryable, $caught->isRetryable());
            }
        }

        self::assertSame(0, $this->countRows(Tables::LEDGER));
    }

    public function testTheBuiltInThrottleLimitsFlowsInsideItsWindowWithTheExactWait(): void
    {
        $service = $this->build([Policies::email(schedule: [1], limits: [300 => 2])]);

        self::assertInstanceOf(Started::class, $service->startFlow($this->actor(), $this->email()));
        $this->clock->advance('+10 seconds');
        self::assertInstanceOf(Started::class, $service->startFlow($this->actor(), $this->email()));
        $this->clock->advance('+10 seconds');

        try {
            $service->startFlow($this->actor(), $this->email());
            self::fail('The third flow inside 300 s must be refused.');
        } catch (VerificationRateLimitedException $exception) {
            self::assertSame(280, $exception->retryAfterSeconds, 'The oldest entry leaves the window 300 s after it was created.');
        }

        self::assertSame(2, $this->countRows(Tables::LEDGER), 'A refused flow leaves no ledger entry.');

        $this->clock->advance('+280 seconds');
        self::assertInstanceOf(Started::class, $service->startFlow($this->actor(), $this->email()));
    }

    public function testTheBuiltInThrottleIsPerActorAndPerPurpose(): void
    {
        $service = $this->build([Policies::email(schedule: [1], limits: [300 => 1]), Policies::reset()]);

        self::assertInstanceOf(Started::class, $service->startFlow($this->actor('1'), $this->email()));
        self::assertInstanceOf(Started::class, $service->startFlow($this->actor('2'), $this->email()), 'Another actor is not limited.');
        self::assertInstanceOf(Started::class, $service->startFlow($this->actor('1'), $this->reset()), 'Another purpose is not limited.');
    }
}
