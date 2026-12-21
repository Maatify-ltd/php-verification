<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration;

use Maatify\Verification\Exception\VerificationInternalException;
use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Repository\Pdo\CodeRepository;
use Maatify\Verification\Repository\Pdo\Connection;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use Maatify\Verification\DTO\FlowRowDTO;
use Maatify\Verification\Repository\Pdo\ScopeRepository;
use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\SchemaFixture;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Tests\Support\TransactionLeak;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * The named-SQL repositories against the real schema: each statement does what it names, conditional transitions
 * change nothing for a stale caller, and the scope lock really serializes two connections.
 */
final class RepositoriesTest extends TestCase
{
    private PDO $pdo;
    private ScopeRepository $scopes;
    private FlowRepository $flows;
    private CodeRepository $codes;
    private DateTimeImmutable $now;

    /** @var array<int, mixed> */
    private array $pipes = [];

    private string $readyFile = '';

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        SchemaFixture::install($this->pdo);
        $this->scopes = new ScopeRepository($this->pdo);
        $this->flows = new FlowRepository($this->pdo);
        $this->codes = new CodeRepository($this->pdo);
        $this->now = new DateTimeImmutable('2026-05-06 07:08:09.123456', new DateTimeZone('UTC'));
    }

    protected function tearDown(): void
    {
        if ($this->readyFile !== '' && is_file($this->readyFile)) {
            unlink($this->readyFile);
        }

        $leaked = TransactionLeak::rollBackAndReport($this->pdo);
        SchemaFixture::drop($this->pdo);
        self::assertFalse($leaked, 'The test left a transaction open on its connection.');
    }

    public function testThePhysicalTableNamesMatchTheShippedSchema(): void
    {
        $sql = (string) file_get_contents(SchemaFixture::file());

        foreach ([Tables::SCOPES, Tables::LEDGER, Tables::CODES] as $table) {
            self::assertStringContainsString('CREATE TABLE `' . $table . '`', $sql);
        }

        self::assertSame(
            [SchemaFixture::SCOPES, SchemaFixture::LEDGER, SchemaFixture::CODES],
            [Tables::SCOPES, Tables::LEDGER, Tables::CODES],
        );
    }

    public function testLockCreatesTheScopeOnceAndReturnsTheSameRowAfterwards(): void
    {
        $actor = $this->actor('42');
        $purpose = new VerificationPurpose('email_verification');

        self::assertNull($this->scopes->find($actor, $purpose));

        $first = $this->scopes->lock($actor, $purpose, $this->now);
        $second = $this->scopes->lock($actor, $purpose, $this->now->modify('+1 hour'));

        self::assertSame($first->id, $second->id);
        self::assertSame('customer', $first->actorType);
        self::assertSame('42', $first->actorId);
        self::assertSame(0, $first->failureTotal);
        self::assertNull($first->latestFlowId);
        self::assertNull($first->failureWindowStartedAt);
        self::assertSame('2026-05-06 07:08:09.123456', $first->createdAt->format('Y-m-d H:i:s.u'));
        self::assertSame($first->createdAt->format('U.u'), $second->createdAt->format('U.u'), 'A later lock must not rewrite creation.');
        self::assertSame(1, $this->rows(Tables::SCOPES));

        $found = $this->scopes->find($actor, $purpose);
        self::assertInstanceOf(ScopeRowDTO::class, $found);
        self::assertSame($first->id, $found->id);
    }

    public function testScopesAreByteExactPerTypeIdAndPurpose(): void
    {
        $purpose = new VerificationPurpose('email_verification');
        $ids = [];
        foreach ([$this->actor('42'), $this->actor('042'), $this->actor('abc'), $this->actor('ABC'), new ActorKey(new ActorType('operator'), '42')] as $actor) {
            $ids[] = $this->scopes->lock($actor, $purpose, $this->now)->id;
        }
        $ids[] = $this->scopes->lock($this->actor('42'), new VerificationPurpose('password_reset'), $this->now)->id;

        self::assertCount(6, array_unique($ids));
        self::assertSame(6, $this->rows(Tables::SCOPES));
    }

    public function testTheScopeLockMakesASecondConnectionWait(): void
    {
        $actor = $this->actor('42');
        $purpose = new VerificationPurpose('email_verification');
        $other = IntegrationDatabase::connect();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->pdo->beginTransaction();
        $held = $this->scopes->lock($actor, $purpose, $this->now);

        $started = microtime(true);
        $waited = null;
        try {
            (new ScopeRepository($other))->lock($actor, $purpose, $this->now);
        } catch (PDOException $exception) {
            $waited = $exception;
        }
        $elapsed = microtime(true) - $started;

        self::assertNotNull($waited, 'A second connection locked a scope that another transaction holds.');
        self::assertSame(1205, $waited->errorInfo[1] ?? null, 'The second connection must hit the lock wait timeout.');
        self::assertGreaterThanOrEqual(0.9, $elapsed, 'The second connection must have waited, not failed fast.');

        // GREEN: once the holder ends its transaction the other connection gets the same scope at once.
        $this->pdo->commit();
        self::assertSame($held->id, (new ScopeRepository($other))->lock($actor, $purpose, $this->now)->id);
    }

    public function testABlockedCreationResumesWithTheExistingIdAfterTheHoldersCommit(): void
    {
        $actor = $this->actor('42');
        $purpose = new VerificationPurpose('email_verification');
        $this->pdo->beginTransaction();
        $held = $this->scopes->lock($actor, $purpose, $this->now);

        $child = $this->startChild();
        $this->waitUntilTheChildRequestsTheLock();
        self::assertTrue($this->childIsRunning($child), 'The child must be blocked on the held scope.');
        $this->pdo->commit();

        self::assertSame((string) $held->id, $this->finishChild($child));
        self::assertSame(1, $this->rows(Tables::SCOPES));
    }

    public function testABlockedCreationInsertsItsOwnRowWhenTheHolderRollsBack(): void
    {
        $this->pdo->beginTransaction();
        $this->scopes->lock($this->actor('42'), new VerificationPurpose('email_verification'), $this->now);

        $child = $this->startChild();
        $this->waitUntilTheChildRequestsTheLock();
        self::assertTrue($this->childIsRunning($child), 'The child must be blocked on the uncommitted scope.');
        $this->pdo->rollBack();

        $id = $this->finishChild($child);
        self::assertMatchesRegularExpression('/\A[1-9]\d*\z/', $id);
        self::assertSame(1, $this->rows(Tables::SCOPES));
        self::assertSame((int) $id, $this->scopes->find($this->actor('42'), new VerificationPurpose('email_verification'))?->id);
    }

    public function testARepositoryRefusesAConnectionThatWouldHideStorageFailures(): void
    {
        $silent = IntegrationDatabase::connect();
        $silent->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        foreach ([ScopeRepository::class, FlowRepository::class, CodeRepository::class] as $class) {
            $refused = false;
            try {
                new $class($silent);
            } catch (InvalidValueException) {
                $refused = true;
            }

            self::assertTrue($refused, $class . ' accepted a silent-mode connection.');
        }
    }

    public function testAnUnusableInsertedIdIsAStorageFaultNotAFlowId(): void
    {
        foreach (['0', '', '-1', '9223372036854775808', 'abc', '01'] as $value) {
            self::assertFalse(self::acceptsAsId($value), $value);
        }

        self::assertTrue(self::acceptsAsId('9223372036854775807'));
        self::assertTrue(self::acceptsAsId('7'));
    }

    public function testAFlowIsInsertedOpenHoldingTheSlotAndReadBackExactly(): void
    {
        $scope = $this->scope();
        $expires = $this->now->modify('+10 minutes');
        $id = $this->flows->insertOpen($scope, $this->now, $expires, 5);

        $flow = $this->flows->find($id);
        self::assertNotNull($flow);
        self::assertSame(FlowStateEnum::Open, $flow->state);
        self::assertSame(1, $flow->activeSlot);
        self::assertSame($scope, $flow->scopeId);
        self::assertSame(0, $flow->flowAttempts);
        self::assertSame(5, $flow->maxAttempts);
        self::assertNull($flow->endedAt);
        self::assertNull($flow->codeId);
        self::assertNull($flow->consumeToken);
        self::assertNull($flow->consumeUntil);
        self::assertNull($flow->budgetMark);
        self::assertSame('2026-05-06 07:08:09.123456', $flow->createdAt->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-05-06 07:18:09.123456', $flow->expiresAt->format('Y-m-d H:i:s.u'));
        self::assertNull($this->flows->find($id + 100));

        self::assertSame([$id], array_map(static fn($row) => $row->id, $this->flows->findLive($scope)));
        self::assertSame($id, $this->flows->findForUpdate($id)?->id);
    }

    public function testASecondLiveFlowIsRefusedByTheDatabaseAndSurfacesAsTheOriginalException(): void
    {
        $scope = $this->scope();
        $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5);

        try {
            $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5);
            self::fail('A second live flow was accepted.');
        } catch (PDOException $exception) {
            self::assertSame(1062, $exception->errorInfo[1] ?? null);
        }
    }

    public function testActivateSucceedsOnlyFromOpenAndIsNotRepeatable(): void
    {
        $scope = $this->scope();
        $flow = $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5);
        $code = $this->codes->insert($flow, str_repeat("\x00\xff", 16), CodeKindEnum::Otp, 1, $this->now, $this->now->modify('+10 minutes'));

        self::assertTrue($this->flows->activate($flow, $code));
        self::assertFalse($this->flows->activate($flow, $code), 'A second activation must not re-issue.');

        $row = $this->flows->find($flow);
        self::assertSame(FlowStateEnum::Active, $row?->state);
        self::assertSame($code, $row->codeId);
        self::assertSame(1, $row->activeSlot, 'Activation keeps the slot.');

        self::assertFalse($this->flows->activate($flow + 50, $code), 'An unknown flow changes nothing.');
    }

    public function testEndMovesALiveFlowToATerminalStateOnceAndFreesTheSlot(): void
    {
        $scope = $this->scope();
        $flow = $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5);
        $endedAt = $this->now->modify('+1 minute');

        self::assertFalse($this->flows->end($flow, [FlowStateEnum::Active], FlowStateEnum::Expired, $endedAt), 'The flow is open, not active.');
        self::assertSame(FlowStateEnum::Open, $this->flows->find($flow)?->state);

        self::assertTrue($this->flows->end($flow, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Superseded, $endedAt));
        self::assertFalse($this->flows->end($flow, [FlowStateEnum::Open, FlowStateEnum::Active], FlowStateEnum::Expired, $endedAt), 'A terminal flow is never changed again.');

        $row = $this->flows->find($flow);
        self::assertInstanceOf(FlowRowDTO::class, $row);
        self::assertSame(FlowStateEnum::Superseded, $row->state);
        self::assertNull($row->activeSlot);
        self::assertSame('2026-05-06 07:09:09.123456', $row->endedAt?->format('Y-m-d H:i:s.u'));
        self::assertSame([], $this->flows->findLive($scope));

        // The slot is free again: a new live flow is accepted.
        self::assertGreaterThan($flow, $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5));
    }

    public function testEndRefusesTargetsAndSourcesItDoesNotOwn(): void
    {
        $flow = $this->flows->insertOpen($this->scope(), $this->now, $this->now->modify('+10 minutes'), 5);

        foreach ([
            [[FlowStateEnum::Open], FlowStateEnum::Active],
            [[FlowStateEnum::Open], FlowStateEnum::Consuming],
            [[FlowStateEnum::Open], FlowStateEnum::ConsumeUnconfirmed],
            [[], FlowStateEnum::Expired],
            [[FlowStateEnum::Consuming], FlowStateEnum::Expired],
            [[FlowStateEnum::Expired], FlowStateEnum::Expired],
        ] as [$from, $to]) {
            try {
                $this->flows->end($flow, $from, $to, $this->now);
                self::fail('The transition was accepted.');
            } catch (VerificationInternalException) {
                self::assertSame(FlowStateEnum::Open, $this->flows->find($flow)?->state);
            }
        }
    }

    public function testChargeAttemptCountsLiveFlowsUpToTheirLimit(): void
    {
        $flow = $this->flows->insertOpen($this->scope(), $this->now, $this->now->modify('+10 minutes'), 3);

        self::assertTrue($this->flows->chargeAttempt($flow), 'A flow without a code is charged like one with a wrong code.');

        $code = $this->codes->insert($flow, str_repeat('a', 32), CodeKindEnum::Token, 3, $this->now, $this->now->modify('+10 minutes'));
        $this->flows->activate($flow, $code);

        self::assertTrue($this->flows->chargeAttempt($flow));
        self::assertTrue($this->flows->chargeAttempt($flow));
        self::assertFalse($this->flows->chargeAttempt($flow), 'The limit is a hard bound.');
        self::assertSame(3, $this->flows->find($flow)?->flowAttempts);

        $this->flows->end($flow, [FlowStateEnum::Active], FlowStateEnum::Exhausted, $this->now);
        self::assertFalse($this->flows->chargeAttempt($flow), 'A terminal flow is never charged.');
    }

    public function testACodeRoundTripsItsRawFingerprintBytesAndIsRedactedWhenDumped(): void
    {
        $flow = $this->flows->insertOpen($this->scope(), $this->now, $this->now->modify('+10 minutes'), 5);
        $fingerprint = random_bytes(32);
        $id = $this->codes->insert($flow, $fingerprint, CodeKindEnum::Token, 7, $this->now, $this->now->modify('+10 minutes'));

        $row = $this->codes->findByFlow($flow);
        self::assertNotNull($row);
        self::assertSame($id, $row->id);
        self::assertSame($flow, $row->flowId);
        self::assertSame($fingerprint, $row->fingerprint, 'Raw bytes must survive storage unchanged.');
        self::assertSame(CodeKindEnum::Token, $row->kind);
        self::assertSame(7, $row->keyVersion);
        self::assertStringNotContainsString(bin2hex($fingerprint), print_r($row, true));
        self::assertNull($this->codes->findByFlow($flow + 1));

        try {
            $this->codes->insert($flow, random_bytes(32), CodeKindEnum::Otp, 1, $this->now, $this->now->modify('+10 minutes'));
            self::fail('A second code for one flow was accepted.');
        } catch (PDOException $exception) {
            self::assertSame(1062, $exception->errorInfo[1] ?? null);
        }
    }

    public function testInstantsAreStoredAsUtcWhateverTheirTimezone(): void
    {
        $scope = $this->scope();
        $local = new DateTimeImmutable('2026-05-06 12:00:00.500000', new DateTimeZone('Asia/Riyadh'));
        $flow = $this->flows->insertOpen($scope, $local, $local->modify('+10 minutes'), 5);

        $row = $this->flows->find($flow);
        self::assertSame('2026-05-06 09:00:00.500000', $row?->createdAt->format('Y-m-d H:i:s.u'));
        self::assertSame('UTC', $row->createdAt->getTimezone()->getName());
    }

    public function testSetLatestFlowRecordsTheNewestFlowOnTheScope(): void
    {
        $scope = $this->scope();
        $flow = $this->flows->insertOpen($scope, $this->now, $this->now->modify('+10 minutes'), 5);

        self::assertTrue($this->scopes->setLatestFlow($scope, $flow));
        self::assertFalse($this->scopes->setLatestFlow($scope + 99, $flow), 'A missing scope changes nothing.');
        self::assertFalse($this->scopes->setLatestFlow($scope, $flow), 'An unchanged pointer is not a change.');

        $row = $this->scopes->find($this->actor('42'), new VerificationPurpose('email_verification'));
        self::assertSame($flow, $row?->latestFlowId);
    }

    private static function acceptsAsId(string $value): bool
    {
        $pdo = new class ($value) extends PDO {
            public function __construct(private readonly string $id) {}

            public function lastInsertId(?string $name = null): string
            {
                return $this->id;
            }
        };

        try {
            Connection::insertedId($pdo);
        } catch (VerificationInternalException) {
            return false;
        }

        return true;
    }

    /** @return resource */
    private function startChild(): mixed
    {
        $pipes = [];
        $this->readyFile = sys_get_temp_dir() . '/lock-scope-ready-' . bin2hex(random_bytes(6));
        $environment = array_merge(getenv(), ['VERIFICATION_CHILD_READY_FILE' => $this->readyFile]);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Integration/Support/lock-scope.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        self::assertIsResource($process);
        $this->pipes[(int) $process] = $pipes;

        return $process;
    }

    /**
     * Waits until the child reports it is about to ask for the lock, then gives the lock request time to reach the
     * server. A fixed sleep from the spawn measured process start-up under load, not the wait on the held lock.
     */
    private function waitUntilTheChildRequestsTheLock(): void
    {
        $deadline = microtime(true) + 15.0;

        while (!is_file($this->readyFile) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        self::assertFileExists($this->readyFile, 'The child never reached the point where it asks for the lock.');
        usleep(500_000);
    }

    /** @param resource $process */
    private function childIsRunning(mixed $process): bool
    {
        $status = proc_get_status($process);

        return $status['running'];
    }

    /** @param resource $process */
    private function finishChild(mixed $process): string
    {
        $pipes = $this->pipes[(int) $process];
        self::assertIsArray($pipes);
        $out = is_resource($pipes[1]) ? stream_get_contents($pipes[1]) : '';
        $err = is_resource($pipes[2]) ? stream_get_contents($pipes[2]) : '';
        $status = proc_close($process);

        self::assertSame(0, $status, 'The child failed: ' . (is_string($err) ? $err : ''));

        return is_string($out) ? trim($out) : '';
    }

    private function actor(string $id): ActorKey
    {
        return new ActorKey(new ActorType('customer'), $id);
    }

    private function scope(): int
    {
        return $this->scopes->lock($this->actor('42'), new VerificationPurpose('email_verification'), $this->now)->id;
    }

    private function rows(string $table): int
    {
        $result = $this->pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
        self::assertNotFalse($result);

        return (int) $result->fetchColumn();
    }
}
