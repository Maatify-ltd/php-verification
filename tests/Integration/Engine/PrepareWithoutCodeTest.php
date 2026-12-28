<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\FlowExhaustedException;
use Maatify\Verification\Exception\FlowInvalidatedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\ReservationExpiredException;
use Maatify\Verification\Exception\ReservationSupersededException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Service\CodeFingerprinter;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Tests\Integration\Support\CountingPdo;
use Maatify\Verification\Tests\Integration\Support\FaultingPdo;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\RecordingKeys;
use Maatify\Verification\Tests\Support\CollectingLogger;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\FlowId;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Preparing a flow without a code: the flow stays `open` and never accepts any input by its state, not by the
 * unlikelihood of a match; it is prepared once, by either command; and it costs, waits, asks for keys and fails
 * like a flow whose code was issued.
 */
final class PrepareWithoutCodeTest extends RaceTestCase
{
    private const string FORCED = '482913';

    private function prepared(string $id = '42'): FlowId
    {
        $flow = $this->started($id);
        $this->service->prepareWithoutCode($flow);

        return $flow;
    }

    /** Makes the comparison return a genuine match: the stored value becomes the fingerprint of a known code. */
    private function forceMatch(FlowId $flow, string $id = '42'): void
    {
        $fingerprint = (new CodeFingerprinter(StaticKeys::single()))->fingerprint($this->actor($id), $this->email(), $flow->value, CodeKindEnum::Otp, 1, self::FORCED);
        $statement = $this->pdo->prepare('UPDATE `' . Tables::CODES . '` SET `fingerprint` = :fingerprint WHERE `flow_id` = :flow');
        $statement->bindValue(':fingerprint', $fingerprint, PDO::PARAM_LOB);
        $statement->bindValue(':flow', $flow->value, PDO::PARAM_INT);
        $statement->execute();
        self::assertSame(1, $statement->rowCount(), 'The forced fingerprint must really be stored.');
    }

    /** @return array{class-string<Throwable>, string}|null */
    private function refusal(callable $operation): ?array
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            return [$exception::class, $exception->getMessage()];
        }

        return null;
    }

    public function testTheFlowStaysOpenWithOnePreparationRowAndNoCodeLink(): void
    {
        $flow = $this->prepared();
        $row = $this->flowRow($flow);

        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow));
        self::assertNull($row['code_id']);
        self::assertSame(1, $this->intCol($row, 'active_slot'));

        $codes = $this->rows('SELECT `flow_id`, LENGTH(`fingerprint`) AS `bytes`, `kind`, `key_version`, `expires_at` FROM `' . Tables::CODES . '`');
        self::assertCount(1, $codes);
        self::assertSame($flow->value, $this->intCol($codes[0], 'flow_id'));
        self::assertSame(32, $this->intCol($codes[0], 'bytes'));
        self::assertSame('otp', $this->strCol($codes[0], 'kind'));
        self::assertSame(1, $this->intCol($codes[0], 'key_version'));
        self::assertSame($this->strCol($row, 'expires_at'), $this->strCol($codes[0], 'expires_at'));
    }

    /** @return iterable<string, array{ConsumeModeEnum}> */
    public static function consumeModes(): iterable
    {
        yield 'immediate' => [ConsumeModeEnum::ImmediateConsume];
        yield 'transactional' => [ConsumeModeEnum::TransactionalConsume];
    }

    #[DataProvider('consumeModes')]
    public function testAForcedMatchIsAnOrdinaryRefusalThatChargesAndNeverConsumesReservesOrResets(ConsumeModeEnum $mode): void
    {
        $flow = $this->prepared();
        $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), '000000', $flow));
        $this->forceMatch($flow);
        $window = $this->scopeRow()['failure_window_started_at'];

        self::assertSame(
            InvalidVerificationCodeException::class,
            $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), self::FORCED, $flow, $mode)),
        );

        $row = $this->flowRow($flow);
        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow));
        self::assertSame(2, $this->intCol($row, 'flow_attempts'));
        self::assertNull($row['consume_token']);
        self::assertNull($row['consume_until']);
        self::assertNull($row['budget_mark']);
        $scope = $this->scopeRow();
        self::assertSame(2, $this->intCol($scope, 'failure_total'));
        self::assertSame(0, $this->intCol($scope, 'failure_base'), 'The budget is not reset.');
        self::assertSame($window, $scope['failure_window_started_at']);
    }

    #[DataProvider('consumeModes')]
    public function testTheSameForcedMatchSucceedsOnAFlowWithARealCode(ConsumeModeEnum $mode): void
    {
        $issued = $this->issued();
        $this->forceMatch($issued->flowId);

        self::assertSame($issued->flowId->value, $this->service->verify($this->actor(), $this->email(), self::FORCED, null, $mode)->flowId->value);
        self::assertSame($mode === ConsumeModeEnum::ImmediateConsume ? FlowStateEnum::Consumed : FlowStateEnum::Consuming, $this->stateOf($issued->flowId));
    }

    public function testTheLastForcedMatchExhaustsTheFlowLikeAWrongCode(): void
    {
        $flow = $this->prepared();
        $this->forceMatch($flow);
        $limit = $this->intCol($this->flowRow($flow), 'max_attempts');

        for ($i = 0; $i < $limit; ++$i) {
            self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $this->service->verify($this->actor(), $this->email(), self::FORCED, $flow)));
        }

        self::assertSame(FlowStateEnum::Exhausted, $this->stateOf($flow));
        self::assertTrue($this->service->latestFlow($this->actor(), $this->email())?->exhausted);

        // The flow is still prepared, but its state now answers a repeat of either command.
        self::assertSame(1, $this->countRows(Tables::CODES));
        self::assertSame(FlowExhaustedException::class, $this->thrown(fn() => $this->service->materialize($flow)));
        self::assertSame(FlowExhaustedException::class, $this->thrown(fn() => $this->service->prepareWithoutCode($flow)));
    }

    /** Every order of the two commands on one flow: the second is refused, with the same answer, and changes nothing. */
    public function testAFlowIsPreparedOnceByEitherCommand(): void
    {
        $commands = [
            'code' => fn(FlowId $flow) => $this->service->materialize($flow),
            'no code' => fn(FlowId $flow) => $this->service->prepareWithoutCode($flow),
        ];
        $answers = [];
        $n = 0;

        foreach ($commands as $first => $prepare) {
            foreach ($commands as $second => $again) {
                $flow = $this->started('once' . ++$n);
                $prepare($flow);
                $before = [$this->flowRow($flow), $this->rows('SELECT * FROM `' . Tables::CODES . '` ORDER BY `id`')];
                $answers[] = $this->refusal(fn() => $again($flow));
                self::assertSame($before, [$this->flowRow($flow), $this->rows('SELECT * FROM `' . Tables::CODES . '` ORDER BY `id`')], $first . ' then ' . $second);

                // Past the flow's time, before any operation ended its row, the answer is still the same.
                $this->clock->advance('+1 day');
                $answers[] = $this->refusal(fn() => $again($flow));
                $this->clock->advance('-1 day');
            }
        }

        self::assertCount(8, $answers);
        self::assertSame(FlowAlreadyMaterializedException::class, $answers[0][0] ?? null);
        self::assertCount(1, array_unique(array_map(serialize(...), $answers)), 'The refusal does not say which command prepared the flow.');
    }

    public function testRacingCommandsPrepareAFlowExactlyOnceAndNeverIssueAfterAPreparationWithoutACode(): void
    {
        for ($round = 1; $round <= 6; ++$round) {
            $id = 'race' . $round;
            $flow = $this->started($id);
            $jobs = [
                ['op' => 'materialize', 'actor' => $id, 'flow' => $flow->value],
                ['op' => 'prepare_without_code', 'actor' => $id, 'flow' => $flow->value],
            ];
            $verdicts = $this->race($round % 2 === 0 ? array_reverse($jobs) : $jobs);
            $won = array_values(array_filter($verdicts, static fn(array $v): bool => $v['result'] !== 'error'));
            $lost = array_values(array_filter($verdicts, static fn(array $v): bool => $v['result'] === 'error'));

            self::assertCount(1, $won, 'Exactly one command prepares the flow (round ' . $round . ').');
            self::assertSame(FlowAlreadyMaterializedException::class, $lost[0]['class'] ?? null);
            self::assertCount(1, $this->rows('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $flow->value));
            self::assertSame($won[0]['result'] === 'prepared' ? FlowStateEnum::Open : FlowStateEnum::Active, $this->stateOf($flow));
        }
    }

    /** The race above decides its winner by luck; here each command wins once, while the other waits for its lock. */
    #[DataProvider('winners')]
    public function testTheCommandThatHoldsTheLockWinsAndTheWaitingOneIsRefused(string $winner, string $loser, FlowStateEnum $state): void
    {
        $flow = $this->started();
        $directory = $this->openGate();

        try {
            $first = $this->spawn(['op' => $winner, 'actor' => '42', 'flow' => $flow->value, 'clock' => self::CLOCK, 'pause' => $directory]);
            $this->awaitFile($directory . '/paused');
            $second = $this->spawn(['op' => $loser, 'actor' => '42', 'flow' => $flow->value, 'clock' => self::CLOCK, 'gate' => $directory]);
            $this->release($directory, 1);
            usleep(200_000);
            self::assertTrue(proc_get_status($second['process'])['running'], 'The second command waits for the lock of the first.');
            touch($directory . '/resume');

            self::assertNotSame('error', $this->finish($first)['result']);
            self::assertSame(FlowAlreadyMaterializedException::class, $this->finish($second)['class'] ?? null);
        } finally {
            touch($directory . '/resume');
            $this->closeGate($directory);
        }

        self::assertSame($state, $this->stateOf($flow));
        self::assertSame(1, $this->countRows(Tables::CODES));
    }

    /** @return iterable<string, array{string, string, FlowStateEnum}> */
    public static function winners(): iterable
    {
        yield 'without a code first' => ['prepare_without_code', 'materialize', FlowStateEnum::Open];
        yield 'with a code first' => ['materialize', 'prepare_without_code', FlowStateEnum::Active];
    }

    /**
     * A `verify` on another connection waits for the scope lock while the flow is being prepared, by either command:
     * the server itself ends the wait with a lock timeout. The control is the old pattern, which prepared only one
     * of the two subjects: with nothing to wait for, the refusal comes at once and the difference shows.
     */
    public function testAVerificationWaitsForEitherPreparationAndTheControlThatSkipsOneShowsTheDifference(): void
    {
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $outcomes = [];

        foreach (['materialize', 'prepare_without_code', 'skipped'] as $n => $op) {
            $id = 'wait' . $n;
            $flow = $this->started($id);
            $verify = fn() => $this->service->verify($this->actor($id), $this->email(), 'no-code', $flow);

            if ($op === 'skipped') {
                $outcomes[$op] = $this->waited($verify);

                continue;
            }

            $directory = $this->openGate();

            try {
                $child = $this->spawn(['op' => $op, 'actor' => $id, 'flow' => $flow->value, 'clock' => self::CLOCK, 'pause' => $directory]);
                $this->awaitFile($directory . '/paused');
                $outcomes[$op] = $this->waited($verify);
                touch($directory . '/resume');
                self::assertNotSame('error', $this->finish($child)['result']);
            } finally {
                touch($directory . '/resume');
                $this->closeGate($directory);
            }

            self::assertSame(0, $this->intCol($this->flowRow($flow), 'flow_attempts'), 'A wait that timed out charged nothing.');
            self::assertSame(InvalidVerificationCodeException::class, $this->thrown($verify), 'After the lock is free the refusal is the ordinary one.');
        }

        self::assertSame(['materialize' => true, 'prepare_without_code' => true, 'skipped' => false], $outcomes);
    }

    /** Whether the server reported a lock wait timeout (1205) for the call; an ordinary refusal means it did not wait. */
    private function waited(callable $verify): bool
    {
        try {
            $verify();
        } catch (VerificationInfrastructureException $exception) {
            $cause = $exception->getPrevious();
            self::assertInstanceOf(PDOException::class, $cause);
            self::assertSame(1205, $cause->errorInfo[1] ?? null);

            return true;
        } catch (InvalidVerificationCodeException) {
            return false;
        }

        self::fail('A code that was never issued must not verify.');
    }

    private function awaitFile(string $file): void
    {
        $deadline = microtime(true) + 30;

        while (!is_file($file)) {
            self::assertLessThan($deadline, microtime(true), 'The other process never reached ' . basename($file) . '.');
            usleep(1_000);
        }
    }

    public function testBothPreparationsSendTheSameNumberOfStatementsAndSoDoTheirRepeats(): void
    {
        $counting = IntegrationDatabase::connect(CountingPdo::class);
        self::assertInstanceOf(CountingPdo::class, $counting);
        $service = $this->build(pdo: $counting);
        $a = $this->started('a');
        $b = $this->started('b');
        $count = static function (callable $operation) use ($counting): int {
            $before = $counting->statements;
            $operation();

            return $counting->statements - $before;
        };

        $first = [$count(fn() => $service->materialize($a)), $count(fn() => $service->prepareWithoutCode($b))];
        self::assertGreaterThan(4, $first[0]);
        self::assertSame($first[0], $first[1]);

        $again = [$count(fn() => $this->thrown(fn() => $service->materialize($a))), $count(fn() => $this->thrown(fn() => $service->prepareWithoutCode($b)))];
        self::assertSame($again[0], $again[1]);
    }

    /** @return array{list<string>, array{class-string<Throwable>, string}|null} */
    private function asked(HashKeyProviderInterface $keys, callable $operation): array
    {
        $recording = new RecordingKeys($keys);
        $refusal = $this->refusal(fn() => $operation($this->build(keys: $recording)));

        return [$recording->requests, $refusal];
    }

    public function testBothPreparationsAskForTheSameKeysAndFailTheSameWayWithoutTheCurrentOne(): void
    {
        $a = $this->started('a');
        $b = $this->started('b');
        $missing = new StaticKeys([], 1);

        $with = $this->asked($missing, fn(CoreVerificationService $s) => $s->materialize($a));
        $without = $this->asked($missing, fn(CoreVerificationService $s) => $s->prepareWithoutCode($b));
        self::assertSame($with, $without);
        self::assertSame(VerificationKeyUnavailableException::class, $without[1][0] ?? null);
        self::assertSame(0, $this->countRows(Tables::CODES), 'Nothing is kept, so the preparation can be retried.');

        $with = $this->asked(StaticKeys::single(), fn(CoreVerificationService $s) => $s->materialize($a));
        $without = $this->asked(StaticKeys::single(), fn(CoreVerificationService $s) => $s->prepareWithoutCode($b));
        self::assertSame($with, $without);
        self::assertSame([['current', 'key 1'], null], $without);
    }

    public function testAfterARotationAVerificationAsksForTheStoredVersionOfBothAndReportsItsAbsenceAsAKeyFault(): void
    {
        $code = $this->service->materialize($this->started('a'))->reveal();
        $this->prepared('b');
        $wrong = $this->wrong($code);
        $both = new StaticKeys([1 => str_repeat('k', 32), 2 => str_repeat('n', 32)], 2);
        $onlyNew = new StaticKeys([2 => str_repeat('n', 32)], 2);
        $verify = fn(string $id): callable => fn(CoreVerificationService $s) => $s->verify($this->actor($id), $this->email(), $wrong);

        $rotated = $this->asked($both, $verify('a'));
        self::assertSame($rotated, $this->asked($both, $verify('b')));
        self::assertSame(['key 1'], $rotated[0]);
        self::assertSame(InvalidVerificationCodeException::class, $rotated[1][0] ?? null);

        $before = [$this->intCol($this->scopeRow('a'), 'failure_total'), $this->intCol($this->scopeRow('b'), 'failure_total')];
        $unavailable = $this->asked($onlyNew, $verify('a'));
        self::assertSame($unavailable, $this->asked($onlyNew, $verify('b')));
        self::assertSame(VerificationKeyUnavailableException::class, $unavailable[1][0] ?? null, 'A key fault is not disguised as a wrong code.');
        self::assertSame($before, [$this->intCol($this->scopeRow('a'), 'failure_total'), $this->intCol($this->scopeRow('b'), 'failure_total')], 'It charges nothing.');
    }

    public function testAnOpenFlowThatWasNotPreparedYetIsStillRefusedUnderTheCurrentKey(): void
    {
        $this->started();
        $asked = $this->asked(new StaticKeys([2 => str_repeat('n', 32)], 2), fn(CoreVerificationService $s) => $s->verify($this->actor(), $this->email(), '000000'));

        self::assertSame(['current', 'key 2'], $asked[0]);
        self::assertSame(InvalidVerificationCodeException::class, $asked[1][0] ?? null);
    }

    public function testEveryEndedOrUnknownFlowIsRefusedLikeMaterialize(): void
    {
        $expected = [
            'superseded' => ReservationSupersededException::class,
            'invalidated' => FlowInvalidatedException::class,
            'expired' => ReservationExpiredException::class,
            'exhausted' => FlowExhaustedException::class,
            'released' => ReservationExpiredException::class,
        ];

        foreach ($expected as $state => $exception) {
            $flow = $this->started($state);
            $this->pdo->exec("UPDATE `" . Tables::LEDGER . "` SET `state` = '" . $state . "', `active_slot` = NULL, `ended_at` = `created_at` WHERE `id` = " . $flow->value);
            $with = $this->refusal(fn() => $this->service->materialize($flow));
            self::assertSame($with, $this->refusal(fn() => $this->service->prepareWithoutCode($flow)), $state);
            self::assertSame($exception, $with[0] ?? null, $state);
        }

        self::assertSame(ReservationExpiredException::class, $this->thrown(fn() => $this->service->prepareWithoutCode(new FlowId(999_999))));
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    /** The policy of the flow's pair was removed after the flow started. */
    public function testBothPreparationsFailClosedWhenThePolicyIsNoLongerRegistered(): void
    {
        $flow = $this->started();
        $service = $this->build([Policies::reset()]);

        self::assertSame(PolicyNotRegisteredException::class, $this->thrown(fn() => $service->materialize($flow)));
        self::assertSame(PolicyNotRegisteredException::class, $this->thrown(fn() => $service->prepareWithoutCode($flow)));
        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow));
        self::assertSame(0, $this->countRows(Tables::CODES), 'Neither prepared the flow.');

        $this->service->prepareWithoutCode($flow);
        self::assertSame(1, $this->countRows(Tables::CODES), 'With the policy back the flow can still be prepared.');
    }

    public function testAFlowPastItsTimeIsEndedExpiredAndNotPrepared(): void
    {
        $flow = $this->started();
        $this->clock->advance('+1 day');

        self::assertSame(ReservationExpiredException::class, $this->thrown(fn() => $this->service->prepareWithoutCode($flow)));
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($flow));
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testItRefusesToRunInsideAnOpenTransaction(): void
    {
        $flow = $this->started();
        $this->pdo->beginTransaction();

        try {
            self::assertSame(ActiveTransactionException::class, $this->thrown(fn() => $this->service->prepareWithoutCode($flow)));
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testErasureAndThePurgeDeleteThePreparationRowThoughTheFlowDoesNotLinkIt(): void
    {
        $this->prepared('erased');
        self::assertTrue($this->service->eraseActor($this->actor('erased'))->isComplete());
        self::assertSame([0, 0, 0], [$this->countRows(Tables::CODES), $this->countRows(Tables::LEDGER), $this->countRows(Tables::SCOPES)]);

        $flow = $this->prepared('purged');
        $purge = VerificationFactory::purgeFromPdo($this->pdo, new VerificationPolicyRegistry([Policies::email(), Policies::reset()]), $this->clock);
        $this->clock->advance('+1 day');
        $purge->run(86_400 * 7);
        self::assertSame(FlowStateEnum::Expired, $this->stateOf($flow));
        self::assertSame(1, $this->countRows(Tables::CODES), 'Inside the retention the row is kept.');

        $this->clock->advance('+8 days');
        $report = $purge->run(86_400 * 7);
        self::assertSame(1, $report->flowsDeleted);
        self::assertSame([0, 0], [$this->countRows(Tables::CODES), $this->countRows(Tables::LEDGER)]);
    }

    /** A failing `issue` releases its own unissued flow, but never one that another worker prepared without a code. */
    public function testTheCleanupOfAFailedIssueLeavesAPreparedFlowAlone(): void
    {
        $prepared = $this->prepared('prepared');
        $unprepared = $this->started('unprepared');
        $cleanup = new \ReflectionMethod(CoreVerificationService::class, 'releaseUnissued');

        $cleanup->invoke($this->service, $prepared);
        $cleanup->invoke($this->service, $unprepared);

        self::assertSame(FlowStateEnum::Open, $this->stateOf($prepared));
        self::assertSame(FlowStateEnum::Released, $this->stateOf($unprepared));
    }

    public function testAStorageFailureIsReportedAndLoggedIdenticallyForBothPreparations(): void
    {
        $seen = [];

        foreach (['a', 'b'] as $id) {
            $flow = $this->started($id);
            $holder = $this->holdScopeLocks();
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $logger = new CollectingLogger();
            $service = $this->build(logger: $logger);
            $refusal = $this->refusal(fn() => $id === 'a' ? $service->materialize($flow) : $service->prepareWithoutCode($flow));
            $holder->rollBack();
            $seen[] = [$refusal, $logger->lines, $logger->contexts];
            self::assertNotSame([], $logger->lines);
            self::assertSame(VerificationInfrastructureException::class, $refusal[0] ?? null);
        }

        self::assertSame($seen[0], $seen[1]);
        self::assertSame(0, $this->countRows(Tables::CODES));
    }

    public function testAnUnknownCommitThatWentThroughLeavesTheFlowPrepared(): void
    {
        $flow = $this->started();
        $pdo = IntegrationDatabase::connect(FaultingPdo::class);
        self::assertInstanceOf(FaultingPdo::class, $pdo);
        $pdo->failCommit(1, true);
        $service = $this->build(pdo: $pdo);

        self::assertSame(PDOException::class, $this->thrown(fn() => $service->prepareWithoutCode($flow)));
        self::assertSame(FlowAlreadyMaterializedException::class, $this->thrown(fn() => $this->service->prepareWithoutCode($flow)));
        self::assertSame(FlowStateEnum::Open, $this->stateOf($flow));
    }
}
