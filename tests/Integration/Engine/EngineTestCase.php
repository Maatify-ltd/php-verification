<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\SchemaFixture;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Tests\Support\TransactionLeak;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Shared set-up of the engine's integration tests: a clean schema per test, a clock the test moves, fixed keys
 * and the two shared policies, over a real MariaDB.
 */
abstract class EngineTestCase extends TestCase
{
    protected PDO $pdo;
    protected MutableClock $clock;
    protected CoreVerificationService $service;

    /** @var list<PDO> Connections holding locks for a test; always rolled back before the schema is dropped. */
    private array $holders = [];

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        SchemaFixture::install($this->pdo);
        $this->clock = MutableClock::at('2026-06-01 10:00:00');
        $this->service = $this->build();
    }

    protected function tearDown(): void
    {
        foreach ($this->holders as $holder) {
            if ($holder->inTransaction()) {
                $holder->rollBack();
            }
        }

        $this->holders = [];
        $leaked = TransactionLeak::rollBackAndReport($this->pdo);
        SchemaFixture::drop($this->pdo);
        self::assertFalse($leaked, 'The test left a transaction open on the connection the service uses.');
    }

    /**
     * @param list<VerificationPolicy>|null $policies
     */
    protected function build(
        ?array $policies = null,
        ?HashKeyProviderInterface $keys = null,
        ?IssuanceThrottleInterface $throttle = null,
        ?PDO $pdo = null,
        ?VerificationReadCacheInterface $cache = null,
        int $reservationSeconds = 30,
        int $readCacheTtl = 30,
        ?\Psr\Log\LoggerInterface $logger = null,
    ): CoreVerificationService {
        return VerificationFactory::fromPdo(
            $pdo ?? $this->pdo,
            new VerificationPolicyRegistry($policies ?? [Policies::email(), Policies::reset()]),
            $keys ?? StaticKeys::single(),
            $this->clock,
            $throttle,
            cache: $cache,
            consumeReservationSeconds: $reservationSeconds,
            readCacheTtlSeconds: $readCacheTtl,
            logger: $logger,
        );
    }

    /**
     * A second connection that locks every scope row inside an open transaction, so an operation on this
     * test's connection has to wait for it (and, with a short lock timeout, fails). Rolled back in `tearDown`
     * at the latest, so a failing assertion cannot leave the schema locked.
     */
    protected function holdScopeLocks(): PDO
    {
        $holder = IntegrationDatabase::connect();
        $this->holders[] = $holder;
        $holder->beginTransaction();
        $locked = $holder->query('SELECT * FROM `' . Tables::SCOPES . '` FOR UPDATE');
        self::assertNotFalse($locked);
        $locked->fetchAll();

        return $holder;
    }

    /**
     * A second connection standing for a consumer: it holds one flow row locked inside an open transaction, so
     * an operation that touches the row waits for it (or skips it). Rolled back in `tearDown` at the latest.
     */
    protected function holdFlowLock(int $flowId): PDO
    {
        $holder = IntegrationDatabase::connect();
        $this->holders[] = $holder;
        $holder->beginTransaction();
        $locked = $holder->query('SELECT `id` FROM `' . Tables::LEDGER . '` WHERE `id` = ' . $flowId . ' FOR UPDATE');
        self::assertNotFalse($locked);
        $locked->fetchAll();

        return $holder;
    }

    /** A consumer holding one stored code row locked while the flow row and the scope stay free. */
    protected function holdCodeLock(int $flowId): PDO
    {
        $holder = IntegrationDatabase::connect();
        $this->holders[] = $holder;
        $holder->beginTransaction();
        $locked = $holder->query('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ' . $flowId . ' FOR UPDATE');
        self::assertNotFalse($locked);
        self::assertCount(1, $locked->fetchAll(), 'The witness must really hold a code row.');

        return $holder;
    }

    /**
     * A second connection holding the code rows of the given flows locked, whose ledger rows stay free.
     *
     * @param list<int> $flowIds
     */
    protected function holdCodeLocks(array $flowIds): PDO
    {
        $holder = IntegrationDatabase::connect();
        $this->holders[] = $holder;
        $holder->beginTransaction();
        // One equality lock per row: an IN-list over many values can scan, and so lock, the whole table.
        $statement = $holder->prepare('SELECT `id` FROM `' . Tables::CODES . '` WHERE `flow_id` = ? FOR UPDATE');

        foreach ($flowIds as $flowId) {
            $statement->execute([$flowId]);
            self::assertCount(1, $statement->fetchAll(), 'The witness must really hold the code row.');
        }

        return $holder;
    }

    /** A second connection holding exactly one scope row locked. */
    protected function holdOneScopeLock(int $scopeId): PDO
    {
        $holder = IntegrationDatabase::connect();
        $this->holders[] = $holder;
        $holder->beginTransaction();
        $locked = $holder->query('SELECT `id` FROM `' . Tables::SCOPES . '` WHERE `id` = ' . $scopeId . ' FOR UPDATE');
        self::assertNotFalse($locked);
        $locked->fetchAll();

        return $holder;
    }

    protected function actor(string $id = '42', string $type = 'customer'): ActorKey
    {
        return new ActorKey(new ActorType($type), $id);
    }

    protected function email(): VerificationPurpose
    {
        return new VerificationPurpose('email_verification');
    }

    protected function reset(): VerificationPurpose
    {
        return new VerificationPurpose('password_reset');
    }

    /** Issues a code for the default actor and purpose through the public `issue`. */
    protected function issued(string $id = '42'): IssuedCode
    {
        $outcome = $this->service->issue($this->actor($id), $this->email());
        self::assertInstanceOf(IssuedDTO::class, $outcome);

        return $outcome->code;
    }

    protected function started(string $id = '42'): FlowId
    {
        $outcome = $this->service->startFlow($this->actor($id), $this->email());
        self::assertInstanceOf(StartedDTO::class, $outcome);

        return $outcome->flowId;
    }

    /** @return class-string<Throwable>|null The class of the exception `$operation` throws, `null` if none. */
    protected function thrown(callable $operation): ?string
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            return $exception::class;
        }

        return null;
    }

    protected function stateOf(FlowId|int $flow): FlowStateEnum
    {
        $id = $flow instanceof FlowId ? $flow->value : $flow;
        $statement = $this->pdo->prepare('SELECT `state` FROM `' . Tables::LEDGER . '` WHERE `id` = :id');
        $statement->execute(['id' => $id]);
        $state = $statement->fetchColumn();
        self::assertIsString($state);

        return FlowStateEnum::from($state);
    }

    /** @return array<string, mixed> */
    protected function flowRow(FlowId|int $flow): array
    {
        $id = $flow instanceof FlowId ? $flow->value : $flow;
        $statement = $this->pdo->prepare('SELECT * FROM `' . Tables::LEDGER . '` WHERE `id` = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        /** @var array<string, mixed> $row */
        return $row;
    }

    /** @return array<string, mixed> */
    protected function scopeRow(string $id = '42', string $purpose = 'email_verification'): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM `' . Tables::SCOPES . '` WHERE `actor_id` = :id AND `purpose` = :purpose');
        $statement->execute(['id' => $id, 'purpose' => $purpose]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function intCol(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/\A-?\d+\z/', $value) === 1) {
            return (int) $value;
        }

        self::fail('Column ' . $key . ' is not an integer.');
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function strCol(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        if ($value === null || is_string($value)) {
            return $value;
        }

        self::fail('Column ' . $key . ' is not a string.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rows(string $sql): array
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);
        $rows = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::assertIsArray($row);

            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    /** A counter of the server, such as `Innodb_deadlocks` or `Innodb_row_lock_waits`. */
    protected function counter(string $name): int
    {
        return $this->intCol($this->rows('SHOW GLOBAL STATUS LIKE \'' . $name . '\'')[0], 'Value');
    }

    protected function countRows(string $table): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
        self::assertNotFalse($statement);
        $count = $statement->fetchColumn();
        self::assertIsNumeric($count);

        return (int) $count;
    }

    /** A wrong code of the same shape as `$good` (never equal to it). */
    protected function wrong(string $good): string
    {
        return $good === '000000' ? '000001' : '000000';
    }
}
