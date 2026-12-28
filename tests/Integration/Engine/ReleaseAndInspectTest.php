<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\ReleaseNotAllowedException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * `releaseIssuance` (design 3.6, R22) and `inspect` (design 3.2, 3.10).
 */
final class ReleaseAndInspectTest extends EngineTestCase
{
    public function testReleasingTheLiveIssuanceEndsItReleasedAndFreesTheSlot(): void
    {
        $issued = $this->issued();

        self::assertTrue($this->service->releaseIssuance($issued));

        self::assertSame(FlowStateEnum::Released, $this->stateOf($issued->flowId));
        self::assertNull($this->flowRow($issued->flowId)['active_slot']);
        self::assertFalse($this->service->releaseIssuance($issued), 'Releasing twice changes nothing and says so.');
    }

    public function testAReleasedCodeCanNoLongerBeVerified(): void
    {
        $issued = $this->issued();
        $this->service->releaseIssuance($issued);

        self::assertSame(
            \Maatify\Verification\Exception\InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $issued->reveal())),
        );
    }

    /**
     * Release x Verify, sequential: a consumed code is never released and its outcome never changes.
     */
    public function testAConsumedIssuanceIsNeverReleased(): void
    {
        $issued = $this->issued();
        $this->service->verify($this->actor(), $this->email(), $issued->reveal());

        self::assertFalse($this->service->releaseIssuance($issued));
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->flowId));
    }

    /**
     * Release x Issue: releasing an old issuance never touches a newer one.
     */
    public function testReleasingAnOldIssuanceNeverAffectsTheNewerOne(): void
    {
        $old = $this->issued();
        $this->clock->advance('+60 seconds');
        $new = $this->issued();

        self::assertFalse($this->service->releaseIssuance($old), 'The old flow was superseded; it is not the live issuance.');
        self::assertSame(FlowStateEnum::Active, $this->stateOf($new->flowId));
        self::assertSame($new->flowId->value, $this->service->verify($this->actor(), $this->email(), $new->reveal())->flowId->value);
    }

    public function testAnIssuanceWithTheWrongFingerprintIsNotReleased(): void
    {
        $issued = $this->issued();
        $forged = new IssuedCode($issued->flowId, $issued->reveal(), $issued->kind, $issued->expiresAt, str_repeat('x', 32));

        self::assertFalse($this->service->releaseIssuance($forged));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId));
    }

    /**
     * The fingerprint alone is not a capability: release also needs the raw code that produced it, re-derived with
     * the stored kind and key version. An issuance with the right flow and fingerprint but another code is refused.
     */
    public function testAnIssuanceWithTheRightFingerprintButAnotherCodeIsNotReleased(): void
    {
        $issued = $this->issued();
        $forged = new IssuedCode($issued->flowId, $this->wrong($issued->reveal()), $issued->kind, $issued->expiresAt, $issued->fingerprint());

        self::assertFalse($this->service->releaseIssuance($forged));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId));
        self::assertSame($issued->flowId->value, $this->service->verify($this->actor(), $this->email(), $issued->reveal())->flowId->value);
    }

    /** The stored kind decides the derivation; the kind a caller puts on the issuance is not authority. */
    public function testTheKindClaimedByTheCallerIsNotTheAuthorityForTheProof(): void
    {
        $issued = $this->issued();
        $claimed = new IssuedCode($issued->flowId, $issued->reveal(), CodeKindEnum::Token, $issued->expiresAt, $issued->fingerprint());

        self::assertTrue($this->service->releaseIssuance($claimed), 'The proof uses the stored kind, so the genuine code and fingerprint still release.');
        self::assertSame(FlowStateEnum::Released, $this->stateOf($issued->flowId));
    }

    /** A code issued under an earlier key version is still released after the key is rotated. */
    public function testAnIssuanceUnderAnOldKeyVersionStillReleasesAfterRotation(): void
    {
        $keys = new StaticKeys([1 => str_repeat('a', 32), 2 => str_repeat('b', 32)], 1);
        $old = $this->build(keys: $keys);
        $outcome = $old->issue($this->actor(), $this->email());
        self::assertInstanceOf(IssuedDTO::class, $outcome);

        $rotated = $this->build(keys: $keys->withCurrent(2));

        self::assertTrue($rotated->releaseIssuance($outcome->code));
        self::assertSame(FlowStateEnum::Released, $this->stateOf($outcome->code->flowId));
    }

    /** A required key that is gone is an infrastructure fault: nothing is released and nothing is charged. */
    public function testReleaseWithAMissingKeyChangesNothing(): void
    {
        $keys = new StaticKeys([1 => str_repeat('a', 32), 2 => str_repeat('b', 32)], 1);
        $outcome = $this->build(keys: $keys)->issue($this->actor(), $this->email());
        self::assertInstanceOf(IssuedDTO::class, $outcome);
        $issued = $outcome->code;
        $withoutKey = $this->build(keys: new StaticKeys([2 => str_repeat('b', 32)], 2));

        self::assertSame(VerificationKeyUnavailableException::class, $this->thrown(fn() => $withoutKey->releaseIssuance($issued)));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId));
    }

    public function testAnIssuanceThatAlreadyExpiredIsNotReleased(): void
    {
        $issued = $this->issued();
        $this->clock->advance('+10 minutes');

        self::assertFalse($this->service->releaseIssuance($issued));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId), 'Release does not end a flow on the clock; verify and start do.');
    }

    public function testAnEligibilityNeutralPolicyRefusesReleaseAndChangesNothing(): void
    {
        $outcome = $this->service->issue($this->actor(), $this->reset());
        self::assertInstanceOf(IssuedDTO::class, $outcome);

        self::assertSame(ReleaseNotAllowedException::class, $this->thrown(fn() => $this->service->releaseIssuance($outcome->code)));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($outcome->code->flowId));
    }

    /**
     * The released issuance leaves the ladder but never the floor: without the release the next start waits 120 s
     * (two counted steps); with it, the later of 60 s from the first flow and the floor of 60 s from the released
     * one, which is 120 s from the first flow and 60 s after the second.
     */
    public function testReleaseShortensTheLadderButTheFloorStillHolds(): void
    {
        $first = $this->issued();
        $this->clock->advance('+60 seconds');
        $second = $this->issued();

        $beforeRelease = $this->service->startFlow($this->actor(), $this->email());
        self::assertInstanceOf(CooldownActiveDTO::class, $beforeRelease);
        self::assertSame(120, $beforeRelease->retryAfterSeconds, 'Two counted steps wait the second schedule value.');

        self::assertTrue($this->service->releaseIssuance($second));

        $afterRelease = $this->service->startFlow($this->actor(), $this->email());
        self::assertInstanceOf(CooldownActiveDTO::class, $afterRelease);
        self::assertSame(60, $afterRelease->retryAfterSeconds, 'The ladder drops to one step, but the floor of 60 s from the released flow remains.');

        $this->clock->advance('+60 seconds');
        self::assertInstanceOf(StartedDTO::class, $this->service->startFlow($this->actor(), $this->email()));
        self::assertSame(FlowStateEnum::Superseded, $this->stateOf($first->flowId));
    }

    public function testReleaseOwnershipRules(): void
    {
        $issued = $this->issued();

        $this->pdo->beginTransaction();
        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->releaseIssuance($issued)));
        $this->pdo->rollBack();

        self::assertSame(
            NoActiveTransactionException::class,
            $this->thrown(fn() => $this->service->releaseIssuance($issued, TransactionOwnershipEnum::Consumer)),
        );
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId));
    }

    public function testConsumerOwnedReleaseRollsBackWithTheConsumersTransaction(): void
    {
        $issued = $this->issued();

        $this->pdo->beginTransaction();
        self::assertTrue($this->service->releaseIssuance($issued, TransactionOwnershipEnum::Consumer));
        self::assertTrue($this->pdo->inTransaction());
        $this->pdo->rollBack();

        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId), 'The consumer rolled back, so the release never happened.');
    }

    public function testInspectOfAnUnknownScopeIsEmptyAndWritesNothing(): void
    {
        $view = $this->service->inspect($this->actor(), $this->email());

        self::assertSame([], $view->liveFlows);
        self::assertFalse($view->isLive());
        self::assertFalse($view->exhausted);
        self::assertNull($view->nextStartAllowedAt);
        self::assertSame(0, $this->countRows(Tables::SCOPES), 'Reading never creates a scope.');
    }

    public function testInspectShowsTheLiveFlowTheSameWhetherOrNotACodeWasIssued(): void
    {
        $this->started();
        $open = $this->service->inspect($this->actor(), $this->email());

        $this->clock->advance('+60 seconds');
        $second = $this->issued();
        $active = $this->service->inspect($this->actor(), $this->email());

        self::assertCount(1, $open->liveFlows);
        self::assertSame(3, $open->liveFlows[0]->flowAttemptsRemaining);
        self::assertCount(1, $active->liveFlows);
        self::assertSame($second->flowId->value, $active->liveFlows[0]->flowId->value);
        self::assertSame(
            array_keys((array) $open->liveFlows[0]),
            array_keys((array) $active->liveFlows[0]),
            'The view has the same shape with and without a code: it never reveals whether one was issued.',
        );
    }

    public function testInspectJudgesExpiryOnTheClockAndReportsTheCooldownEnd(): void
    {
        $flow = $this->started();

        $inside = $this->service->inspect($this->actor(), $this->email());
        self::assertSame('2026-06-01T10:01:00+00:00', $inside->nextStartAllowedAt?->format('c'));

        $this->clock->advance('+11 minutes');
        $later = $this->service->inspect($this->actor(), $this->email());

        self::assertSame([], $later->liveFlows, 'A flow past its life is not shown, though its row still says open.');
        self::assertNull($later->nextStartAllowedAt, 'The cooldown has passed.');
        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow), 'Inspect only reads.');
    }

    public function testInspectReportsAnExhaustedBudgetAndTheRemainingAttempts(): void
    {
        $issued = $this->issued();
        $wrong = $this->wrong($issued->reveal());

        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong));
        $view = $this->service->inspect($this->actor(), $this->email());
        self::assertSame(2, $view->liveFlows[0]->flowAttemptsRemaining);
        self::assertFalse($view->exhausted);

        for ($i = 0; $i < 4; ++$i) {
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), $wrong));
        }

        self::assertTrue($this->service->inspect($this->actor(), $this->email())->exhausted);
    }

    public function testCachedIsServedFromTheDatabaseUntilACacheExists(): void
    {
        $this->started();

        self::assertEquals(
            $this->service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Fresh),
            $this->service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached),
        );
    }

    /** The policy of the issuance's pair was removed after the code was issued. */
    public function testReleasingAnIssuanceWhosePolicyIsNoLongerRegisteredFailsClosed(): void
    {
        $issued = $this->issued();

        self::assertSame(PolicyNotRegisteredException::class, $this->thrown(fn() => $this->build([Policies::reset()])->releaseIssuance($issued)));
        self::assertSame(FlowStateEnum::Active, $this->stateOf($issued->flowId), 'Nothing was released.');
        self::assertTrue($this->service->releaseIssuance($issued), 'With the policy back the release still works.');
    }

    public function testInspectOfAnUnregisteredPolicyFailsClosed(): void
    {
        self::assertSame(
            PolicyNotRegisteredException::class,
            $this->thrown(fn() => $this->service->inspect($this->actor(), new VerificationPurpose('nope'))),
        );
    }
}
