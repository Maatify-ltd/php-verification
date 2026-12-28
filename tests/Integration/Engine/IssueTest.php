<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use PDOException;
use Maatify\Verification\Service\CodeFingerprinter;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\FlowExhaustedException;
use Maatify\Verification\Exception\FlowInvalidatedException;
use Maatify\Verification\Exception\ReservationExpiredException;
use Maatify\Verification\Exception\ReservationSupersededException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Tests\Integration\Support\FaultingPdo;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\CollectingLogger;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\FlowId;

/**
 * `materialize` and `issue`: the second stage of issuing and the two stages together (design 3.2, 3.9).
 */
final class IssueTest extends EngineTestCase
{
    public function testIssueStoresOnlyTheFingerprintAndReturnsTheRawCodeToTheCallerAlone(): void
    {
        $issued = $this->issued();
        $raw = $issued->reveal();

        self::assertMatchesRegularExpression('/\A\d{6}\z/', $raw);
        self::assertSame(CodeKindEnum::Otp, $issued->kind);

        $flow = $this->flowRow($issued->flowId);
        self::assertSame('active', $flow['state']);
        self::assertSame(1, $this->intCol($flow, 'active_slot'), 'An active flow still holds the live slot.');
        self::assertNotNull($flow['code_id']);

        $rows = $this->rows('SELECT * FROM `' . Tables::CODES . '`');
        self::assertCount(1, $rows);

        $expected = (new CodeFingerprinter(StaticKeys::single()))->fingerprint($this->actor(), $this->email(), $issued->flowId->value, CodeKindEnum::Otp, 1, $raw);
        self::assertSame($expected, $rows[0]['fingerprint'], 'The stored value is the HMAC fingerprint of the documented frame.');
        self::assertSame($expected, $issued->fingerprint());
        self::assertSame(1, $this->intCol($rows[0], 'key_version'));
        self::assertSame('otp', $rows[0]['kind']);
        self::assertSame($flow['expires_at'], $rows[0]['expires_at'], 'A code lives exactly as long as its flow.');

        foreach ($rows[0] as $column => $value) {
            self::assertStringNotContainsString($raw, is_string($value) ? $value : '', 'The raw code must not appear in column ' . $column . '.');
        }
    }

    public function testAnIssuedCodeNeverShowsItsSecretWhenDumped(): void
    {
        $issued = $this->issued();

        self::assertStringNotContainsString($issued->reveal(), print_r($issued, true));
        self::assertStringNotContainsString($issued->reveal(), print_r($issued->__debugInfo(), true));
    }

    public function testAnotherCodeKindIsGeneratedAndStoredAccordingToThePolicy(): void
    {
        $service = $this->build([Policies::email(kind: CodeKindEnum::Token, length: 32)]);
        $outcome = $service->issue($this->actor(), $this->email());

        self::assertInstanceOf(IssuedDTO::class, $outcome);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $outcome->code->reveal(), '32 bytes as unpadded base64url.');

        self::assertSame('token', $this->rows('SELECT `kind` FROM `' . Tables::CODES . '`')[0]['kind']);
    }

    public function testIssueReportsTheCooldownAndAnExistingLiveFlowAsResults(): void
    {
        $this->issued();

        $cooldown = $this->service->issue($this->actor(), $this->email());
        self::assertInstanceOf(CooldownActiveDTO::class, $cooldown);
        self::assertSame(60, $cooldown->retryAfterSeconds);

        $this->clock->advance('+60 seconds');
        self::assertInstanceOf(AlreadyActiveDTO::class, $this->service->issue($this->actor(), $this->email(), IssueModeEnum::OnlyIfNoActive));
        self::assertSame(1, $this->countRows(Tables::CODES), 'A refused issue creates no second code.');
    }

    public function testMaterializeRunsOnlyOncePerFlow(): void
    {
        $flow = $this->started();
        $this->service->materialize($flow);

        self::assertSame(FlowAlreadyMaterializedException::class, $this->thrown(fn() => $this->service->materialize($flow)));
        self::assertSame(1, $this->countRows(Tables::CODES), 'Re-running never yields a second secret.');
    }

    public function testALateWorkerNeverIssuesForASupersededFlowHoweverLateItIs(): void
    {
        $first = $this->started();
        $this->clock->advance('+60 seconds');
        $second = $this->started();
        $this->clock->advance('+5 minutes');

        self::assertSame(ReservationSupersededException::class, $this->thrown(fn() => $this->service->materialize($first)));
        self::assertSame(0, $this->countRows(Tables::CODES));
        self::assertSame(FlowStateEnum::Superseded, $this->stateOf($first));
        self::assertSame(FlowStateEnum::Open, $this->stateOf($second));
    }

    public function testMaterializeAfterTheFlowExpiredIsRefusedAndEndsTheFlowExpired(): void
    {
        $flow = $this->started();
        $this->clock->advance('+10 minutes');

        self::assertSame(ReservationExpiredException::class, $this->thrown(fn() => $this->service->materialize($flow)));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($flow), 'The refusal keeps its effect: the flow is ended.');
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testMaterializeOfAnUnknownFlowIsRefusedAsExpired(): void
    {
        self::assertSame(ReservationExpiredException::class, $this->thrown(fn() => $this->service->materialize(new FlowId(999))));
    }

    /**
     * A flow ended by the consumer or by exhaustion cannot issue; each state maps to its own refusal.
     */
    public function testMaterializeRefusesEveryNonOpenStateWithItsOwnException(): void
    {
        $cases = [
            'invalidated' => FlowInvalidatedException::class,
            'exhausted' => FlowExhaustedException::class,
            'expired' => ReservationExpiredException::class,
            'superseded' => ReservationSupersededException::class,
        ];

        foreach ($cases as $state => $expected) {
            $flow = $this->started('s' . $state);
            $this->pdo->exec(
                "UPDATE `" . Tables::LEDGER . "` SET `state` = '" . $state . "', `active_slot` = NULL, `ended_at` = `created_at` WHERE `id` = " . $flow->value,
            );

            self::assertSame($expected, $this->thrown(fn() => $this->service->materialize($flow)), 'State ' . $state);
        }

        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testMaterializeRefusesAnOpenFlowThatAlreadyUsedItsAttempts(): void
    {
        $flow = $this->started();
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . '` SET `flow_attempts` = `max_attempts` WHERE `id` = ' . $flow->value);

        self::assertSame(FlowExhaustedException::class, $this->thrown(fn() => $this->service->materialize($flow)));
        self::assertSame(FlowStateEnum::Exhausted, $this->stateOf($flow));
    }

    public function testBothStagesRefuseToRunInsideAnOpenTransaction(): void
    {
        $flow = $this->started();
        $this->pdo->beginTransaction();

        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->materialize($flow)));
        self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->issue($this->actor('7'), $this->email())));

        $this->pdo->rollBack();
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testAMissingKeyFailsIssueWithoutALeakedSecretAndReleasesTheFlowBestEffort(): void
    {
        $service = $this->build(keys: new StaticKeys([], 1));

        self::assertSame(VerificationKeyUnavailableException::class, $this->thrown(fn() => $service->issue($this->actor(), $this->email())));

        self::assertSame(0, $this->countRows(Tables::CODES));
        self::assertSame(FlowStateEnum::Released, $this->stateOf(1), 'No secret left the library, so the flow is released and holds no slot.');
        self::assertNull($this->flowRow(1)['active_slot']);
    }

    public function testMaterializeOnAFlowReleasedBeforeAnyCodeWasIssuedDoesNotClaimACodeExists(): void
    {
        $broken = $this->build(keys: new StaticKeys([], 1));
        self::assertSame(VerificationKeyUnavailableException::class, $this->thrown(fn() => $broken->issue($this->actor(), $this->email())));
        self::assertSame(FlowStateEnum::Released, $this->stateOf(1));
        self::assertSame(0, $this->countRows(Tables::CODES));

        $caught = null;

        try {
            $this->service->materialize(new FlowId(1));
        } catch (\Throwable $caught) {
        }

        self::assertInstanceOf(ReservationExpiredException::class, $caught, 'No code was ever issued, so the flow is simply gone for issuing; the caller starts a new one.');
        self::assertStringNotContainsString('already issued', $caught->getMessage());
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testMaterializeOnAReleasedIssuedFlowStillReportsTheCodeAlreadyIssued(): void
    {
        $issued = $this->issued();
        self::assertTrue($this->service->releaseIssuance($issued));

        self::assertSame(FlowAlreadyMaterializedException::class, $this->thrown(fn() => $this->service->materialize($issued->flowId)));
    }

    public function testAMissingKeyLeavesAMaterializedOnlyFlowOpenForARetry(): void
    {
        $flow = $this->started();
        $broken = $this->build(keys: new StaticKeys([], 1));

        self::assertSame(VerificationKeyUnavailableException::class, $this->thrown(fn() => $broken->materialize($flow)));
        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow));

        $issued = $this->service->materialize($flow);
        self::assertSame($flow->value, $issued->flowId->value, 'With the key back the same flow issues normally.');
    }

    /**
     * The second stage's commit outcome is unknown and the work DID commit: the flow is `active` with its code. The
     * caller gets the original storage error and never the raw code; the committed issuance stays, counted by the
     * cooldown, and nothing more is sent on the connection whose commit failed (DEC-009).
     */
    public function testAnUnknownMaterializeCommitThatDidCommitIsLeftAsItIs(): void
    {
        $logger = $this->issueWithALostSecondCommit(true);

        $flow = $this->rows('SELECT `id`, `state` FROM `' . Tables::LEDGER . '`');
        self::assertCount(1, $flow);
        self::assertSame('active', $this->strCol($flow[0], 'state'), 'The committed issuance must not be released.');
        self::assertSame(1, $this->countRows(Tables::CODES), 'Its code row is kept.');
        self::assertCount(1, $logger->lines);
    }

    /**
     * The commit never reached the server: nothing was issued, and the flow is left `open` until it expires or is
     * replaced. Releasing it would need the connection whose commit has just failed (DEC-009).
     */
    public function testAnUnknownMaterializeCommitThatDidNotCommitLeavesTheFlowOpen(): void
    {
        $logger = $this->issueWithALostSecondCommit(false);

        $flow = $this->rows('SELECT `id`, `state` FROM `' . Tables::LEDGER . '`');
        self::assertCount(1, $flow);
        self::assertSame('open', $this->strCol($flow[0], 'state'));
        self::assertSame(0, $this->countRows(Tables::CODES), 'No code was stored.');
        self::assertSame(['warning: The commit that issues a code failed; its flow is left as the database has it.'], $logger->lines);
        self::assertSame([['flow_id' => $this->intCol($flow[0], 'id'), 'exception' => PDOException::class]], $logger->contexts, 'The class of the failure and never its message.');

        $this->clock->advance('+301 seconds');
        self::assertInstanceOf(IssuedDTO::class, $this->service->issue($this->actor(), $this->email()), 'After the wait a new issue replaces it, on a sound connection.');
        self::assertSame(FlowStateEnum::Superseded, $this->stateOf($this->intCol($flow[0], 'id')));
    }

    /** `issue` on a connection that loses the answer to the second commit, the one that issues the code. */
    private function issueWithALostSecondCommit(bool $commitFirst): CollectingLogger
    {
        $pdo = IntegrationDatabase::connect(FaultingPdo::class);
        self::assertInstanceOf(FaultingPdo::class, $pdo);
        $pdo->failCommit(2, $commitFirst);
        $logger = new CollectingLogger();
        $service = $this->build(pdo: $pdo, logger: $logger);

        self::assertSame(PDOException::class, $this->thrown(fn() => $service->issue($this->actor(), $this->email())), 'A lost connection is not classified as retryable and reaches the caller as it is.');
        self::assertSame(0, $pdo->usesAfterTheFailure, 'A failed commit is no evidence that the connection can be used again.');

        return $logger;
    }

    public function testNewIssuanceUsesTheCurrentKeyVersion(): void
    {
        $keys = new StaticKeys([1 => str_repeat('a', 32), 2 => str_repeat('b', 32)], 2);
        $issued = $this->build(keys: $keys)->issue($this->actor(), $this->email());

        self::assertInstanceOf(IssuedDTO::class, $issued);
        self::assertSame(2, $this->intCol($this->rows('SELECT `key_version` FROM `' . Tables::CODES . '`')[0], 'key_version'));
    }

    /**
     * A lock wait timeout is an infrastructure failure: the operation fails as a whole and writes nothing.
     */
    public function testALockTimeoutIsAnInfrastructureFailureThatWritesNothing(): void
    {
        $this->started();
        $holder = $this->holdScopeLocks();

        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $flow = new FlowId(1);

        self::assertSame(VerificationInfrastructureException::class, $this->thrown(fn() => $this->service->materialize($flow)));

        $holder->rollBack();
        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow));
        self::assertSame(0, $this->countRows(Tables::CODES));
    }
}
