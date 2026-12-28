<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration;

use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Integration\Support\SchemaFixture;
use Maatify\Verification\Tests\Support\TransactionLeak;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gate G2: every constraint the schema declares is proven RED (the wrong row or transition is rejected by that
 * exact constraint) and GREEN (the right one is accepted). The RED proof is isolated: the violation names the
 * constraint, and once that constraint alone is dropped the same row is accepted, so no other constraint was
 * responsible.
 */
final class SchemaConstraintsTest extends TestCase
{
    private const int CHECK_VIOLATION = 4025;
    private const int DUPLICATE_KEY = 1062;

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        SchemaFixture::install($this->pdo);
    }

    protected function tearDown(): void
    {
        $leaked = TransactionLeak::rollBackAndReport($this->pdo);
        SchemaFixture::drop($this->pdo);
        self::assertFalse($leaked, 'The test left a transaction open on its connection.');
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function violations(): array
    {
        /** @var array<string, array{string, string, array<string, mixed>}> $cases */
        $cases = [];
        $scopes = SchemaFixture::SCOPES;
        $ledger = SchemaFixture::LEDGER;
        $codes = SchemaFixture::CODES;

        foreach (['Customer', '1abc', '_x', 'a-b', "ab\n", ''] as $i => $type) {
            self::add($cases, 'actor type ' . $i, $scopes, 'chk_maa_verification_scopes_actor_type', ['actor_type' => $type]);
        }
        foreach (['', 'a b', "ab\n", 'a/b', 'a,b'] as $i => $id) {
            self::add($cases, 'actor id ' . $i, $scopes, 'chk_maa_verification_scopes_actor_id', ['actor_id' => $id]);
        }
        foreach (['Email', '9x', "otp\n", 'a-b', ''] as $i => $purpose) {
            self::add($cases, 'purpose ' . $i, $scopes, 'chk_maa_verification_scopes_purpose', ['purpose' => $purpose]);
        }
        self::add($cases, 'failure base above total', $scopes, 'chk_maa_verification_scopes_budget', ['failure_total' => 1, 'failure_base' => 2]);

        self::add($cases, 'unknown state', $ledger, 'chk_maa_verification_ledger_state', ['state' => 'bogus', 'active_slot' => null, 'ended_at' => '2026-01-01 00:01:00.000000']);
        self::add($cases, 'slot 0', $ledger, 'chk_maa_verification_ledger_slot_value', ['active_slot' => 0]);
        self::add($cases, 'active flow outside slot 1', $ledger, 'chk_maa_verification_ledger_slot_value', ['state' => 'active', 'code_id' => 7, 'active_slot' => 2]);
        self::add($cases, 'reserved flow outside slot 1', $ledger, 'chk_maa_verification_ledger_slot_value', ['state' => 'consuming', 'code_id' => 7, 'consume_token' => 'T', 'consume_until' => '2026-01-01 00:05:00.000000', 'budget_mark' => 0, 'active_slot' => 2]);
        self::add($cases, 'live without slot', $ledger, 'chk_maa_verification_ledger_live_holds_slot', ['active_slot' => null]);
        self::add($cases, 'terminal holding the slot', $ledger, 'chk_maa_verification_ledger_live_holds_slot', ['state' => 'expired', 'active_slot' => 1, 'ended_at' => '2026-01-01 00:01:00.000000']);
        self::add($cases, 'terminal without end time', $ledger, 'chk_maa_verification_ledger_ended', ['state' => 'expired', 'active_slot' => null, 'ended_at' => null]);
        self::add($cases, 'live with end time', $ledger, 'chk_maa_verification_ledger_ended', ['ended_at' => '2026-01-01 00:01:00.000000']);
        self::add($cases, 'zero attempt limit', $ledger, 'chk_maa_verification_ledger_attempts', ['max_attempts' => 0, 'flow_attempts' => 0]);
        self::add($cases, 'attempts above limit', $ledger, 'chk_maa_verification_ledger_attempts', ['max_attempts' => 5, 'flow_attempts' => 6]);
        self::add($cases, 'expiry equals creation', $ledger, 'chk_maa_verification_ledger_expiry', ['expires_at' => '2026-01-01 00:00:00.000000']);
        self::add($cases, 'open flow with a code', $ledger, 'chk_maa_verification_ledger_code_link', ['code_id' => 7]);
        self::add($cases, 'active flow without a code', $ledger, 'chk_maa_verification_ledger_code_link', ['state' => 'active', 'code_id' => null]);
        self::add($cases, 'token without reservation end', $ledger, 'chk_maa_verification_ledger_reservation', ['consume_token' => 'T', 'consume_until' => null]);
        self::add($cases, 'reservation end without token', $ledger, 'chk_maa_verification_ledger_reservation', ['consume_token' => null, 'consume_until' => '2026-01-01 00:05:00.000000']);
        self::add($cases, 'consuming without token', $ledger, 'chk_maa_verification_ledger_reservation', ['state' => 'consuming', 'code_id' => 7, 'consume_token' => null, 'consume_until' => null, 'budget_mark' => 0]);
        self::add($cases, 'consuming without budget mark', $ledger, 'chk_maa_verification_ledger_reservation', ['state' => 'consuming', 'code_id' => 7, 'consume_token' => 'T', 'consume_until' => '2026-01-01 00:05:00.000000', 'budget_mark' => null]);

        self::add($cases, 'short fingerprint', $codes, 'chk_maa_verification_codes_fingerprint', ['fingerprint' => str_repeat('a', 31)]);
        self::add($cases, 'unknown kind', $codes, 'chk_maa_verification_codes_kind', ['kind' => 'sms']);
        self::add($cases, 'key version zero', $codes, 'chk_maa_verification_codes_key_version', ['key_version' => 0]);
        self::add($cases, 'code expiry equals creation', $codes, 'chk_maa_verification_codes_expiry', ['expires_at' => '2026-01-01 00:00:00.000000']);

        return $cases;
    }

    /**
     * @param array<string, array{string, string, array<string, mixed>}> $cases
     * @param array<string, mixed> $row
     */
    private static function add(array &$cases, string $name, string $table, string $constraint, array $row): void
    {
        $cases[$name] = [$table, $constraint, $row];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('violations')]
    public function testEachCheckConstraintRejectsItsViolationAndOnlyItDoes(string $table, string $constraint, array $overrides): void
    {
        $row = $this->row($table, $overrides);

        $error = $this->failure(fn() => $this->insert($table, $row));
        self::assertNotNull($error, 'The violating row was accepted.');
        self::assertSame(self::CHECK_VIOLATION, $error->errorInfo[1] ?? null, $error->getMessage());
        self::assertStringContainsString($constraint, $error->getMessage());

        // Isolation: with only this constraint gone, the very same row is accepted.
        $this->pdo->exec('ALTER TABLE `' . $table . '` DROP CONSTRAINT `' . $constraint . '`');
        self::assertNull($this->failure(fn() => $this->insert($table, $row)), 'Another constraint also rejects this row.');
    }

    public function testTheBaselineRowsAreAccepted(): void
    {
        foreach ([SchemaFixture::SCOPES, SchemaFixture::LEDGER, SchemaFixture::CODES] as $table) {
            self::assertNull($this->failure(fn() => $this->insert($table, $this->row($table, []))), $table);
        }
    }

    public function testEveryLegalStateAndSlotCombinationIsAccepted(): void
    {
        $terminal = ['consumed', 'expired', 'exhausted', 'superseded', 'invalidated', 'released', 'consume_unconfirmed'];
        $scope = 0;
        foreach ($terminal as $state) {
            $scope++;
            $this->scopeId($scope);
            self::assertNull($this->failure(fn() => $this->insert(SchemaFixture::LEDGER, $this->row(SchemaFixture::LEDGER, [
                'scope_id' => $scope,
                'state' => $state,
                'active_slot' => null,
                'ended_at' => '2026-01-01 00:01:00.000000',
            ]))), $state);
        }

        $this->scopeId(50);
        self::assertNull($this->failure(fn() => $this->insert(SchemaFixture::LEDGER, $this->row(SchemaFixture::LEDGER, [
            'scope_id' => 50,
            'state' => 'consuming',
            'code_id' => 7,
            'consume_token' => 'T',
            'consume_until' => '2026-01-01 00:05:00.000000',
            'budget_mark' => 0,
        ]))), 'consuming');
        $this->scopeId(51);
        self::assertNull($this->failure(fn() => $this->insert(SchemaFixture::LEDGER, $this->row(SchemaFixture::LEDGER, [
            'scope_id' => 51,
            'state' => 'active',
            'code_id' => 8,
        ]))), 'active');
    }

    public function testOnlyOneLiveFlowPerScopeIsAcceptedAndTerminalRowsDoNotCount(): void
    {
        $this->scopeId(1);
        $this->scopeId(2);
        $live = $this->row(SchemaFixture::LEDGER, ['scope_id' => 1]);
        $this->insert(SchemaFixture::LEDGER, $live);

        $second = $this->failure(fn() => $this->insert(SchemaFixture::LEDGER, $live));
        self::assertNotNull($second);
        self::assertSame(self::DUPLICATE_KEY, $second->errorInfo[1] ?? null);
        self::assertStringContainsString('uq_maa_verification_ledger_live_slot', $second->getMessage());

        // GREEN: another scope, and any number of terminal rows in the same scope.
        self::assertNull($this->failure(fn() => $this->insert(SchemaFixture::LEDGER, $this->row(SchemaFixture::LEDGER, ['scope_id' => 2]))));
        foreach (['expired', 'released', 'consumed'] as $state) {
            self::assertNull($this->failure(fn() => $this->insert(SchemaFixture::LEDGER, $this->row(SchemaFixture::LEDGER, [
                'scope_id' => 1,
                'state' => $state,
                'active_slot' => null,
                'ended_at' => '2026-01-01 00:01:00.000000',
            ]))));
        }

        // Isolation: without the unique key the second live flow is accepted.
        $this->pdo->exec('ALTER TABLE `' . SchemaFixture::LEDGER . '` DROP INDEX `uq_maa_verification_ledger_live_slot`');
        self::assertNull($this->failure(fn() => $this->insert(SchemaFixture::LEDGER, $live)));
    }

    /** The number `startFlow` stores before it moves the new flow to slot 1, for the highest flow id the library reads. */
    public function testAFlowBeingStartedMayHoldAnotherNumberButCanNeverGetACodeThere(): void
    {
        $this->scopeId(1);
        $ledger = SchemaFixture::LEDGER;
        $this->insert($ledger, $this->row($ledger, ['scope_id' => 1, 'active_slot' => PHP_INT_MAX]));

        $error = $this->failure(fn() => $this->pdo->exec("UPDATE `$ledger` SET state = 'active', code_id = 7 WHERE id = 1"));
        self::assertNotNull($error);
        self::assertSame(self::CHECK_VIOLATION, $error->errorInfo[1] ?? null);

        self::assertSame(1, $this->pdo->exec("UPDATE `$ledger` SET active_slot = 1 WHERE id = 1"));
        self::assertSame(1, $this->pdo->exec("UPDATE `$ledger` SET state = 'active', code_id = 7 WHERE id = 1"));
    }

    public function testALiveFlowCannotBeMovedToATerminalStateWithoutReleasingTheSlot(): void
    {
        $this->scopeId(1);
        $this->insert(SchemaFixture::LEDGER, $this->row(SchemaFixture::LEDGER, ['scope_id' => 1]));
        $ledger = SchemaFixture::LEDGER;

        foreach (["state = 'expired'", "state = 'expired', ended_at = '2026-01-01 00:01:00.000000'", "active_slot = NULL"] as $half) {
            $error = $this->failure(fn() => $this->pdo->exec("UPDATE `$ledger` SET $half WHERE id = 1"));
            self::assertNotNull($error, $half);
            self::assertSame(self::CHECK_VIOLATION, $error->errorInfo[1] ?? null, $half);
        }

        // GREEN: the complete transition (state, slot and end time together) is accepted.
        self::assertSame(1, $this->pdo->exec("UPDATE `$ledger` SET state = 'expired', active_slot = NULL, ended_at = '2026-01-01 00:01:00.000000' WHERE id = 1"));

        // A reserved flow may be released back to active and keeps its slot.
        $this->scopeId(2);
        $this->insert($ledger, $this->row($ledger, ['scope_id' => 2, 'state' => 'consuming', 'code_id' => 7, 'consume_token' => 'T', 'consume_until' => '2026-01-01 00:05:00.000000', 'budget_mark' => 0]));
        self::assertSame(1, $this->pdo->exec("UPDATE `$ledger` SET state = 'active', consume_token = NULL, consume_until = NULL WHERE scope_id = 2"));
    }

    public function testIdentityIsByteExactCaseSensitiveAndPreservesLeadingZeros(): void
    {
        $scopes = SchemaFixture::SCOPES;
        $base = $this->row($scopes, []);

        $this->insert($scopes, $base);
        $duplicate = $this->failure(fn() => $this->insert($scopes, $base));
        self::assertNotNull($duplicate);
        self::assertSame(self::DUPLICATE_KEY, $duplicate->errorInfo[1] ?? null);
        self::assertStringContainsString('uq_maa_verification_scopes_key', $duplicate->getMessage());

        // GREEN: values the value objects treat as different are different to the unique key too.
        foreach ([['actor_id' => '42'], ['actor_id' => '042'], ['actor_id' => 'ABC'], ['actor_id' => 'abc'], ['purpose' => 'email_verification_x'], ['actor_type' => 'operator']] as $change) {
            if (($change['actor_id'] ?? null) === '42') {
                continue;
            }
            self::assertNull($this->failure(fn() => $this->insert($scopes, [...$base, ...$change])), json_encode($change, JSON_THROW_ON_ERROR));
        }

        // RED for the collation: the same key under a case-insensitive collation merges ABC and abc.
        $this->pdo->exec('DELETE FROM `' . $scopes . '`');
        $this->pdo->exec('ALTER TABLE `' . $scopes . '` MODIFY `actor_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL');
        $this->insert($scopes, [...$base, 'actor_id' => 'abc']);
        $merged = $this->failure(fn() => $this->insert($scopes, [...$base, 'actor_id' => 'ABC']));
        self::assertNotNull($merged, 'The collation is not what keeps case apart.');
        self::assertSame(self::DUPLICATE_KEY, $merged->errorInfo[1] ?? null);
    }

    public function testNonAsciiIdentifiersAndOverlongValuesAreRejected(): void
    {
        $long = $this->failure(fn() => $this->insert(SchemaFixture::CODES, $this->row(SchemaFixture::CODES, ['fingerprint' => str_repeat('a', 33)])));
        self::assertNotNull($long, 'A 33-byte fingerprint was accepted.');
        self::assertSame(1406, $long->errorInfo[1] ?? null);

        foreach ([[1366, ['actor_id' => 'é']], [1406, ['actor_id' => str_repeat('a', 65)]], [1406, ['actor_type' => str_repeat('a', 33)]], [1406, ['purpose' => str_repeat('a', 65)]]] as [$code, $change]) {
            $error = $this->failure(fn() => $this->insert(SchemaFixture::SCOPES, [...$this->row(SchemaFixture::SCOPES, []), ...$change]));
            self::assertNotNull($error, json_encode($change, JSON_THROW_ON_ERROR));
            self::assertSame($code, $error->errorInfo[1] ?? null, json_encode($change, JSON_THROW_ON_ERROR));
        }

        foreach ([['actor_id' => str_repeat('a', 64)], ['actor_type' => 'a' . str_repeat('b', 31)], ['purpose' => 'a' . str_repeat('b', 63)]] as $change) {
            self::assertNull($this->failure(fn() => $this->insert(SchemaFixture::SCOPES, [...$this->row(SchemaFixture::SCOPES, []), ...$change])));
        }
    }

    public function testACodeBelongsToExactlyOneFlowAndAFlowHasAtMostOneCode(): void
    {
        $codes = SchemaFixture::CODES;
        $this->insert($codes, $this->row($codes, ['flow_id' => 1]));

        $error = $this->failure(fn() => $this->insert($codes, $this->row($codes, ['flow_id' => 1])));
        self::assertNotNull($error);
        self::assertSame(self::DUPLICATE_KEY, $error->errorInfo[1] ?? null);
        self::assertStringContainsString('uq_maa_verification_codes_flow', $error->getMessage());
        self::assertNull($this->failure(fn() => $this->insert($codes, $this->row($codes, ['flow_id' => 2]))));

        $this->pdo->exec('ALTER TABLE `' . $codes . '` DROP INDEX `uq_maa_verification_codes_flow`');
        self::assertNull($this->failure(fn() => $this->insert($codes, $this->row($codes, ['flow_id' => 1]))));
    }

    public function testAFlowLinksToAtMostOneCodeRow(): void
    {
        $this->scopeId(1);
        $this->scopeId(2);
        $ledger = SchemaFixture::LEDGER;
        $this->insert($ledger, $this->row($ledger, ['scope_id' => 1, 'state' => 'active', 'code_id' => 9]));

        $error = $this->failure(fn() => $this->insert($ledger, $this->row($ledger, ['scope_id' => 2, 'state' => 'active', 'code_id' => 9])));
        self::assertNotNull($error);
        self::assertSame(self::DUPLICATE_KEY, $error->errorInfo[1] ?? null);
        self::assertStringContainsString('uq_maa_verification_ledger_code', $error->getMessage());

        $this->pdo->exec('ALTER TABLE `' . $ledger . '` DROP INDEX `uq_maa_verification_ledger_code`');
        self::assertNull($this->failure(fn() => $this->insert($ledger, $this->row($ledger, ['scope_id' => 2, 'state' => 'active', 'code_id' => 9]))));
    }

    public function testTimestampsKeepMicrosecondsExactly(): void
    {
        $scopes = SchemaFixture::SCOPES;
        $this->insert($scopes, $this->row($scopes, ['created_at' => '2026-03-04 05:06:07.123456']));

        $read = $this->pdo->query("SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s.%f') FROM `$scopes`");
        self::assertNotFalse($read);
        self::assertSame('2026-03-04 05:06:07.123456', $read->fetchColumn());
    }

    public function testTheTablesCarryNoForeignKeysAndAreInnoDbWithBinaryIdentityColumns(): void
    {
        $foreign = $this->pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND TABLE_NAME LIKE 'maa\\_verification\\_%'");
        self::assertNotFalse($foreign);
        self::assertSame(0, (int) $foreign->fetchColumn());

        $engines = $this->pdo->query("SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'maa\\_verification\\_%'");
        self::assertNotFalse($engines);
        self::assertSame(['InnoDB'], $engines->fetchAll(PDO::FETCH_COLUMN));

        $collations = $this->pdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maa_verification_scopes' AND COLUMN_NAME IN ('actor_type','actor_id','purpose')");
        self::assertNotFalse($collations);
        self::assertSame(['ascii_bin', 'ascii_bin', 'ascii_bin'], $collations->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function row(string $table, array $overrides): array
    {
        $defaults = match ($table) {
            SchemaFixture::SCOPES => [
                'actor_type' => 'customer',
                'actor_id' => '42',
                'purpose' => 'email_verification',
                'latest_flow_id' => null,
                'failure_total' => 0,
                'failure_base' => 0,
                'failure_window_started_at' => null,
                'created_at' => '2026-01-01 00:00:00.000000',
            ],
            SchemaFixture::LEDGER => [
                'scope_id' => 1,
                'state' => 'open',
                'active_slot' => 1,
                'created_at' => '2026-01-01 00:00:00.000000',
                'expires_at' => '2026-01-01 00:10:00.000000',
                'ended_at' => null,
                'flow_attempts' => 0,
                'max_attempts' => 5,
                'code_id' => null,
                'consume_token' => null,
                'consume_until' => null,
                'budget_mark' => null,
            ],
            default => [
                'flow_id' => 1,
                'fingerprint' => str_repeat('a', 32),
                'kind' => 'otp',
                'key_version' => 1,
                'created_at' => '2026-01-01 00:00:00.000000',
                'expires_at' => '2026-01-01 00:10:00.000000',
            ],
        };

        return [...$defaults, ...$overrides];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): void
    {
        $columns = array_keys($row);
        $statement = $this->pdo->prepare(
            'INSERT INTO `' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES (:' . implode(', :', $columns) . ')',
        );

        foreach ($row as $column => $value) {
            $statement->bindValue(':' . $column, $value, $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
        }

        $statement->execute();
    }

    private function scopeId(int $id): void
    {
        $this->insert(SchemaFixture::SCOPES, $this->row(SchemaFixture::SCOPES, ['actor_id' => 'a' . $id]) + ['id' => $id]);
    }

    private function failure(callable $operation): ?PDOException
    {
        try {
            $operation();
        } catch (PDOException $exception) {
            return $exception;
        }

        return null;
    }
}
