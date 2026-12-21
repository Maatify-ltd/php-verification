<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Exception\VerificationInternalException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Identifiers and stored counters at the edges of their storage (#39 F12, F13, F14), on the real `pdo_mysql`
 * driver and MariaDB. Each test installs its own schema in the disposable database and drops it afterwards, so
 * the explicit ids below raise no shared `AUTO_INCREMENT` and leave nothing behind.
 */
final class StorageBoundsTest extends EngineTestCase
{
    private const string GREATEST_INT = '9223372036854775807';
    private const string BEYOND_INT = '9223372036854775808';

    /**
     * Two actors whose scope ids are `$first` and `$second`; the first is a neighbour that no call names.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function idPairs(): iterable
    {
        yield 'at and beyond PHP_INT_MAX' => [self::GREATEST_INT, self::BEYOND_INT, true];
        yield 'ordinary ids (control)' => ['200', '201', false];
    }

    /**
     * Erasing the second actor never erases the first. Beyond `PHP_INT_MAX` the id is refused as a storage fault
     * and nothing is erased or reported complete; with ordinary ids only the second actor goes.
     */
    #[DataProvider('idPairs')]
    public function testErasureNeverReachesAnotherActorsScope(string $first, string $second, bool $beyond): void
    {
        $this->scope($first, 'm');
        $this->scope($second, 'n');
        self::assertSame($second, $this->rawId('n'), 'The driver returns the stored id as it is.');

        if ($beyond) {
            self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->eraseActor($this->actor('n'))));
            self::assertSame([$first, $second], $this->scopeIds(), 'Nothing was erased, the neighbour included.');

            return;
        }

        $report = $this->service->eraseActor($this->actor('n'));
        self::assertSame(ErasureStatusEnum::Erased, $report->database);
        self::assertSame([$first], $this->scopeIds(), 'Only the named actor was erased.');
    }

    /** The greatest `int` is an ordinary id: its own actor is erased, and an unrepresentable neighbour stays. */
    public function testTheGreatestIntIsKeptExactly(): void
    {
        $this->scope(self::GREATEST_INT, 'm');
        $this->scope(self::BEYOND_INT, 'n');

        $report = $this->service->eraseActor($this->actor('m'));
        self::assertTrue($report->isComplete());
        self::assertSame([self::BEYOND_INT], $this->scopeIds());
    }

    /** Invalidating every purpose of the second actor never ends the first actor's live flow. */
    #[DataProvider('idPairs')]
    public function testInvalidationNeverReachesAnotherActorsFlow(string $first, string $second, bool $beyond): void
    {
        $this->scope($first, 'm');
        $this->scope($second, 'n');
        $neighbour = (int) $this->flow($first, 'open', '500');

        if ($beyond) {
            self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->invalidateAllFor($this->actor('n'))));
        } else {
            $this->service->invalidateAllFor($this->actor('n'));
        }

        self::assertSame(FlowStateEnum::Open, $this->stateOf($neighbour), 'The neighbour\'s flow is untouched.');
    }

    /** Reading the second actor never shows the first actor's flow. */
    #[DataProvider('idPairs')]
    public function testAReadNeverShowsAnotherActorsFlow(string $first, string $second, bool $beyond): void
    {
        $this->scope($first, 'm');
        $this->scope($second, 'n');
        $this->flow($first, 'open', '500');

        if ($beyond) {
            self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->inspect($this->actor('n'), $this->email())));

            return;
        }

        self::assertSame([], $this->service->inspect($this->actor('n'), $this->email())->liveFlows);
        self::assertCount(1, $this->service->inspect($this->actor('m'), $this->email())->liveFlows);
    }

    /**
     * The purge deletes idle scopes by id. Beyond `PHP_INT_MAX` it fails as a storage fault before deleting any
     * of them, instead of deleting the first scope twice over; with ordinary ids both idle scopes go.
     */
    #[DataProvider('idPairs')]
    public function testThePurgeNeverDeletesAScopeForAnother(string $first, string $second, bool $beyond): void
    {
        $this->scope($first, 'm');
        $this->scope($second, 'n');
        $purge = VerificationFactory::purgeFromPdo($this->pdo, new VerificationPolicyRegistry([Policies::email(), Policies::reset()]), $this->clock);

        if ($beyond) {
            self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $purge->run(86400)));
            self::assertSame([$first, $second], $this->scopeIds());

            return;
        }

        self::assertSame(2, $purge->run(86400)->scopesDeleted);
        self::assertSame([], $this->scopeIds());
    }

    /**
     * A flow id beyond `PHP_INT_MAX` is refused on every path that reads flow ids back (the purge of ended flows
     * and erasure), and nothing is deleted on the way; the ordinary flow beside it is the control that the same
     * paths would otherwise have deleted it.
     */
    public function testAFlowIdBeyondTheIntegerRangeIsRefusedNotAliased(): void
    {
        $this->scope('200', 'm');
        $this->flow('200', 'expired', '300', 2 * 86400);
        $this->flow('200', 'expired', self::BEYOND_INT, 2 * 86400);
        $purge = VerificationFactory::purgeFromPdo($this->pdo, new VerificationPolicyRegistry([Policies::email(), Policies::reset()]), $this->clock);

        self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $purge->run(86400)));
        self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->eraseActor($this->actor('m'))));
        self::assertSame(['300', self::BEYOND_INT], $this->flowIds(), 'Both rows are still there.');

        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '` WHERE `id` = ' . self::BEYOND_INT);
        self::assertSame(1, $purge->run(86400)->flowsDeleted, 'Without it, the ordinary row is purged.');
        self::assertSame([], $this->flowIds());
    }

    /**
     * Two actors with ordinary scopes and flows, each with an issued code, whose code rows then carry the ids
     * `$first` and `$second` (the flows' links follow them). Erasing the second actor reads its code id back
     * before deleting by it: beyond `PHP_INT_MAX` that id is refused and both codes stay linked, where a cast
     * would have deleted the first actor's code instead; with ordinary ids only the second code goes.
     */
    #[DataProvider('idPairs')]
    public function testErasureNeverDeletesAnotherActorsCode(string $first, string $second, bool $beyond): void
    {
        $this->issued('m');
        $this->issued('n');
        $this->moveCode('m', $first);
        $this->moveCode('n', $second);
        self::assertSame(['m' => $first, 'n' => $second], $this->codeLinks(), 'Each flow is linked to its own code.');

        if ($beyond) {
            self::assertSame(VerificationInternalException::class, $this->thrown(fn() => $this->service->eraseActor($this->actor('n'))), 'No erasure is reported.');
            self::assertSame(['m' => $first, 'n' => $second], $this->codeLinks(), 'Both codes and their links are kept.');

            return;
        }

        self::assertTrue($this->service->eraseActor($this->actor('n'))->isComplete());
        self::assertSame(['m' => $first], $this->codeLinks(), 'Only the named actor\'s code was erased.');
    }

    /**
     * `maxAttempts` is stored per flow in a 16-bit column. 65535 is accepted, stored and used; 65536 is refused
     * when the policy is built, so nothing is started and no storage error is reached.
     */
    public function testTheLargestStoredAttemptLimitIsAcceptedAndTheNextIsRefusedUpFront(): void
    {
        $service = $this->build([self::policyWith(65535)]);
        $started = $service->startFlow($this->actor(), $this->email());
        self::assertInstanceOf(StartedDTO::class, $started);
        self::assertSame(65535, $this->intCol($this->flowRow($started->flowId), 'max_attempts'));
        self::assertInstanceOf(IssuedDTO::class, $service->issue($this->actor('43'), $this->email()));

        self::assertSame(InvalidPolicyException::class, $this->thrown(fn() => $this->build([self::policyWith(65536)])->startFlow($this->actor('44'), $this->email())));
        self::assertSame(0, $this->countRowsWhere(Tables::SCOPES, "`actor_id` = '44'"));
    }

    /**
     * The key version is stored with the code in a 16-bit column. 65535 issues and verifies; 65536 is a
     * configuration fault (not retryable) raised before the key is derived or the code row is written. The flow
     * was already started and committed by then; `issue` releases it on a best-effort basis, and here that release
     * succeeds: the flow ends `released` with no code, and the error carries no key material.
     */
    public function testTheLargestStoredKeyVersionIsUsedAndTheNextIsAConfigurationFault(): void
    {
        $key = str_repeat('k', 32);
        $service = $this->build(keys: new StaticKeys([65535 => $key], 65535));
        $issued = $service->issue($this->actor(), $this->email());
        self::assertInstanceOf(IssuedDTO::class, $issued);
        self::assertSame('65535', $this->scalar('SELECT `key_version` FROM `' . Tables::CODES . '`'));
        self::assertFalse($service->verify($this->actor(), $this->email(), $issued->code->reveal(), $issued->code->flowId)->isReserved(), 'Verified and consumed with that version.');
        self::assertSame(FlowStateEnum::Consumed, $this->stateOf($issued->code->flowId));

        $service = $this->build(keys: new StaticKeys([65536 => $key], 65536));

        try {
            $service->issue($this->actor('43'), $this->email());
            self::fail('A key version the code row cannot hold must be refused.');
        } catch (VerificationKeyUnavailableException $exception) {
            self::assertFalse($exception->isRetryable(), 'A configuration fault, not a temporary one.');
            self::assertStringNotContainsString($key, $exception->getMessage());
        }

        $flow = $this->rows('SELECT l.`id`, l.`state`, l.`code_id` FROM `' . Tables::LEDGER . '` l JOIN `' . Tables::SCOPES . "` s ON s.`id` = l.`scope_id` WHERE s.`actor_id` = '43'");
        self::assertCount(1, $flow);
        self::assertSame(FlowStateEnum::Released->value, $flow[0]['state'], 'The unissued flow is released.');
        self::assertNull($flow[0]['code_id']);
        self::assertSame(1, $this->countRows(Tables::CODES), 'No code row was written for it.');
    }

    private static function policyWith(int $attempts): VerificationPolicy
    {
        return new VerificationPolicy(
            actorType: new ActorType('customer'),
            purpose: new VerificationPurpose('email_verification'),
            codeKind: CodeKindEnum::Otp,
            codeLength: 6,
            ttlSeconds: 600,
            maxAttempts: $attempts,
            verificationFailureBudget: $attempts,
            failureBudgetWindowSeconds: 3600,
            resendCooldownSchedule: [60],
            resendCooldownWindowSeconds: 3600,
        );
    }

    /** A scope row of `customer`/`email_verification` with an explicit id, written as a decimal literal. */
    private function scope(string $id, string $actorId): void
    {
        $statement = $this->pdo->prepare('INSERT INTO `' . Tables::SCOPES . '` (`id`, `actor_type`, `actor_id`, `purpose`, `created_at`) VALUES (' . $id . ", 'customer', :actor, 'email_verification', :at)");
        $statement->execute(['actor' => $actorId, 'at' => $this->clock->now()->format('Y-m-d H:i:s.u')]);
    }

    /** A ledger row with an explicit id in the given scope, created `$ageSeconds` ago. */
    private function flow(string $scopeId, string $state, string $id, int $ageSeconds = 0): string
    {
        $live = $state === 'open';
        $created = $this->clock->now()->modify('-' . $ageSeconds . ' seconds');
        $statement = $this->pdo->prepare(
            'INSERT INTO `' . Tables::LEDGER . '` (`id`, `scope_id`, `state`, `active_slot`, `created_at`, `expires_at`, `ended_at`, `max_attempts`) '
            . 'VALUES (' . $id . ', ' . $scopeId . ', :state, :slot, :created, :expires, :ended, 3)',
        );
        $statement->execute([
            'state' => $state,
            'slot' => $live ? 1 : null,
            'created' => $created->format('Y-m-d H:i:s.u'),
            'expires' => $created->modify('+600 seconds')->format('Y-m-d H:i:s.u'),
            'ended' => $live ? null : $created->modify('+60 seconds')->format('Y-m-d H:i:s.u'),
        ]);

        return $id;
    }

    /** Gives the code row of the actor's flow the id `$codeId` and points the flow's link at it. */
    private function moveCode(string $actorId, string $codeId): void
    {
        $flowId = $this->scalar('SELECT l.`id` FROM `' . Tables::LEDGER . '` l JOIN `' . Tables::SCOPES . "` s ON s.`id` = l.`scope_id` WHERE s.`actor_id` = '" . $actorId . "'");
        $this->pdo->exec('UPDATE `' . Tables::CODES . '` SET `id` = ' . $codeId . ' WHERE `flow_id` = ' . $flowId);
        $this->pdo->exec('UPDATE `' . Tables::LEDGER . '` SET `code_id` = ' . $codeId . ' WHERE `id` = ' . $flowId);
    }

    /**
     * Actor id => the id of the code row its flow links to, for links that point at an existing code of that flow.
     *
     * @return array<string, string>
     */
    private function codeLinks(): array
    {
        $links = [];

        foreach ($this->rows('SELECT s.`actor_id`, c.`id` AS `code` FROM `' . Tables::LEDGER . '` l JOIN `' . Tables::SCOPES . '` s ON s.`id` = l.`scope_id` JOIN `' . Tables::CODES . '` c ON c.`id` = l.`code_id` AND c.`flow_id` = l.`id` ORDER BY s.`actor_id`') as $row) {
            $actor = $row['actor_id'];
            $code = $row['code'];
            self::assertIsString($actor);
            self::assertTrue(is_int($code) || is_string($code));
            $links[$actor] = (string) $code;
        }

        return $links;
    }

    private function rawId(string $actorId): string
    {
        return $this->scalar('SELECT `id` FROM `' . Tables::SCOPES . "` WHERE `actor_id` = '" . $actorId . "'");
    }

    /** @return list<string> */
    private function scopeIds(): array
    {
        return $this->column('SELECT `id` FROM `' . Tables::SCOPES . '` ORDER BY `id`');
    }

    /** @return list<string> */
    private function flowIds(): array
    {
        return $this->column('SELECT `id` FROM `' . Tables::LEDGER . '` ORDER BY `id`');
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);
        $values = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $value) {
            self::assertTrue(is_int($value) || is_string($value));
            $values[] = (string) $value;
        }

        return $values;
    }

    private function scalar(string $sql): string
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);
        $value = $statement->fetchColumn();
        self::assertTrue(is_int($value) || is_string($value), 'A single integer or string value.');

        return (string) $value;
    }

    private function countRowsWhere(string $table, string $where): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $where);
    }
}
