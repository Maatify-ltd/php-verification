<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Transaction ownership (D18, design 3.8): tests (3), (4), (5), (6) and (8). Tests (1) and (2) live with `startFlow`
 * (`StartFlowTest`) and (7) is the static check in `tests/Unit/Engine/NoTransactionManagerTest`.
 */
final class OwnershipTest extends EngineTestCase
{
    /**
     * Test (3): with Library ownership every operation refuses an open transaction, and writes nothing.
     */
    public function testEveryOperationRefusesAnOpenTransactionInLibraryMode(): void
    {
        $issued = $this->issued('7');
        $flow = $this->started('8');
        $before = [$this->countRows(Tables::LEDGER), $this->countRows(Tables::CODES), $this->countRows(Tables::SCOPES)];

        $this->pdo->beginTransaction();

        $operations = [
            'startFlow' => fn() => $this->service->startFlow($this->actor(), $this->email()),
            'materialize' => fn() => $this->service->materialize($flow),
            'prepareWithoutCode' => fn() => $this->service->prepareWithoutCode($flow),
            'issue' => fn() => $this->service->issue($this->actor(), $this->email()),
            'verify' => fn() => $this->service->verify($this->actor('7'), $this->email(), $issued->reveal()),
            'releaseIssuance' => fn() => $this->service->releaseIssuance($issued),
            'invalidateAllFor' => fn() => $this->service->invalidateAllFor($this->actor('7')),
            'eraseActor' => fn() => $this->service->eraseActor($this->actor('7')),
        ];

        foreach ($operations as $name => $operation) {
            self::assertSame(ActiveTransactionException::class, $this->thrown($operation), $name);
        }

        $this->pdo->rollBack();

        self::assertSame($before, [$this->countRows(Tables::LEDGER), $this->countRows(Tables::CODES), $this->countRows(Tables::SCOPES)]);
    }

    /** Test (3), the other half: Consumer ownership without a transaction, for every operation that accepts it. */
    public function testEveryConsumerOwnedOperationRequiresAnOpenTransaction(): void
    {
        $issued = $this->issued('7');
        $operations = [
            'startFlow' => fn() => $this->service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer),
            'releaseIssuance' => fn() => $this->service->releaseIssuance($issued, TransactionOwnershipEnum::Consumer),
            'invalidateAllFor' => fn() => $this->service->invalidateAllFor($this->actor('7'), null, TransactionOwnershipEnum::Consumer),
        ];

        foreach ($operations as $name => $operation) {
            self::assertSame(NoActiveTransactionException::class, $this->thrown($operation), $name);
        }
    }

    /**
     * Test (8), `finalizeConsumption` (D21): it is Consumer-owned only, so it needs the consumer's open transaction
     * and changes nothing without one; `verify` in `TransactionalConsume` and `releaseConsumption` stay Library-owned
     * and refuse an open transaction, also without writing anything.
     */
    public function testFinalizeIsConsumerOwnedAndTheOtherReservationOperationsAreLibraryOwned(): void
    {
        $issued = $this->issued();
        $reservation = $this->service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)->reservation;
        self::assertInstanceOf(ConsumeReservation::class, $reservation);

        self::assertSame(NoActiveTransactionException::class, $this->thrown(fn() => $this->service->finalizeConsumption($reservation)));
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId), 'Nothing changed without a transaction.');

        $this->pdo->beginTransaction();

        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->releaseConsumption($reservation)));
        self::assertSame(
            ActiveTransactionException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal(), mode: ConsumeModeEnum::TransactionalConsume)),
        );
        self::assertSame(FlowStateEnum::Consuming, $this->stateOf($reservation->flowId));

        $this->service->finalizeConsumption($reservation);
        $this->pdo->commit();

        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($reservation->flowId));
    }

    /**
     * Test (4): `issue`, `materialize`, `prepareWithoutCode` and `verify` take no ownership parameter at all, so they cannot join a
     * consumer's transaction; the refusal is the same exception and the state is untouched.
     */
    public function testIssueMaterializeAndVerifyHaveNoConsumerOwnedForm(): void
    {
        foreach (['issue', 'materialize', 'prepareWithoutCode', 'verify'] as $name) {
            $method = new \ReflectionMethod($this->service, $name);

            foreach ($method->getParameters() as $parameter) {
                self::assertNotSame(TransactionOwnershipEnum::class, $parameter->getType() instanceof \ReflectionNamedType ? $parameter->getType()->getName() : null, $name);
            }
        }

        $this->pdo->beginTransaction();
        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->issue($this->actor(), $this->email())));
        $this->pdo->rollBack();
    }

    private function twoPerHourService(?IssuanceThrottleInterface $throttle = null): \Maatify\Verification\Service\CoreVerificationService
    {
        return $this->build([
            new VerificationPolicy(
                actorType: new ActorType('customer'),
                purpose: new VerificationPurpose('email_verification'),
                codeKind: \Maatify\Verification\Enum\CodeKindEnum::Otp,
                codeLength: 6,
                ttlSeconds: 600,
                maxAttempts: 3,
                verificationFailureBudget: 5,
                failureBudgetWindowSeconds: 3600,
                resendCooldownSchedule: [60],
                resendCooldownWindowSeconds: 3600,
                issuanceLimits: [3600 => 2],
            ),
            Policies::reset(),
        ], throttle: $throttle);
    }

    /**
     * Test (5): the built-in throttle counts the ledger, so a consumer's rollback refunds the attempt and its
     * commit makes the count final, exactly like the flow itself.
     */
    public function testTheBuiltInThrottleRollsBackWithTheConsumerAndIsFinalAfterTheCommit(): void
    {
        $service = $this->twoPerHourService();

        for ($try = 0; $try < 4; ++$try) {
            $this->pdo->beginTransaction();
            self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer));
            $this->pdo->rollBack();
            $this->clock->advance('+61 seconds');
        }

        self::assertSame(0, $this->countRows(Tables::LEDGER), 'Four rolled-back attempts counted for nothing.');

        for ($committed = 0; $committed < 2; ++$committed) {
            $this->pdo->beginTransaction();
            self::assertInstanceOf(StartedDTO::class, $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer));
            $this->pdo->commit();
            $this->clock->advance('+61 seconds');
        }

        self::assertSame(
            VerificationRateLimitedException::class,
            $this->thrown(fn() => $service->startFlow($this->actor(), $this->email())),
            'Two committed flows fill the hourly limit, so the next one is refused.',
        );
        self::assertSame(2, $this->countRows(Tables::LEDGER));
    }

    /**
     * Test (6): an external throttle keeps its own store, so a consumer's retry after a rollback consumes one more
     * call. That is the documented, conservative behaviour: it never lets an attempt through uncounted.
     */
    public function testAnExternalThrottleConsumesOneExtraCallPerConsumerRetry(): void
    {
        $throttle = new class implements IssuanceThrottleInterface {
            public int $calls = 0;

            public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
            {
                ++$this->calls;
            }
        };
        $service = $this->build(throttle: $throttle);

        $this->pdo->beginTransaction();
        $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer);
        $this->pdo->rollBack();

        $this->pdo->beginTransaction();
        $service->startFlow($this->actor(), $this->email(), IssueModeEnum::ReplaceActive, TransactionOwnershipEnum::Consumer);
        $this->pdo->commit();

        self::assertSame(2, $throttle->calls, 'One call for the rolled-back attempt, one for its retry.');
        self::assertSame(1, $this->countRows(Tables::LEDGER), 'Only the committed attempt left a flow.');
    }
}
