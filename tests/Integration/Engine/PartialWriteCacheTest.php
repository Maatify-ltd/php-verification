<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Tests\Integration\Support\FaultingPdo;
use Maatify\Verification\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Verification\Tests\Support\HookedReadCache;
use Maatify\Verification\Tests\Support\ThrowingLogger;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * `invalidateAllFor` and `eraseActor` commit each scope (each erase batch) on its own. When a later step fails, what
 * already committed stays, so the cached views of the actor must be dropped even though the caller gets an error;
 * the error is the original one, whatever the drop or the logger does; and nothing whose outcome is unknown is rerun.
 */
final class PartialWriteCacheTest extends EngineTestCase
{
    private int $drops = 0;

    private function counted(HookedReadCache $cache): HookedReadCache
    {
        $cache->onInvalidate = function (ActorKey $actor): void {
            ++$this->drops;
        };

        return $cache;
    }

    /** Issues on both purposes (email first, so its scope comes first) and fills the cache for the email view. */
    private function issuedOnBoth(CoreVerificationService $service): FlowId
    {
        $first = $service->issue($this->actor(), $this->email());
        $second = $service->issue($this->actor(), $this->reset());
        self::assertInstanceOf(IssuedDTO::class, $first);
        self::assertInstanceOf(IssuedDTO::class, $second);
        self::assertTrue($service->inspect($this->actor(), $this->email(), ReadConsistencyEnum::Cached)->isLive(), 'The email view is cached.');
        $this->drops = 0;

        return $second->code->flowId;
    }

    private function assertCachedIsFresh(CoreVerificationService $service, VerificationPurpose $purpose, string $message): void
    {
        self::assertEquals(
            $service->inspect($this->actor(), $purpose, ReadConsistencyEnum::Fresh),
            $service->inspect($this->actor(), $purpose, ReadConsistencyEnum::Cached),
            $message,
        );
    }

    private function lockSecondScope(): void
    {
        $this->holdOneScopeLock($this->intCol($this->scopeRow('42', 'password_reset'), 'id'));
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    }

    private function caught(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $thrown) {
            return $thrown;
        }

        self::fail('The operation was expected to fail.');
    }

    public function testAnErasureThatFailsOnALaterScopeDropsTheViewOfTheScopeItErased(): void
    {
        $service = $this->build(cache: $this->counted(new HookedReadCache(new InMemoryReadCache($this->clock))));
        $kept = $this->issuedOnBoth($service);
        $this->lockSecondScope();

        $failure = $this->caught(fn() => $service->eraseActor($this->actor()));

        self::assertInstanceOf(VerificationInfrastructureException::class, $failure, 'The original lock timeout, as a retryable error.');
        self::assertInstanceOf(PDOException::class, $failure->getPrevious());
        self::assertSame([], $this->rows("SELECT `id` FROM `" . Tables::SCOPES . "` WHERE `purpose` = 'email_verification'"), 'The first scope was erased and committed.');
        self::assertSame(FlowStateEnum::Active, $this->stateOf($kept), 'The second scope was not.');
        $this->assertCachedIsFresh($service, $this->email(), 'The erased scope is not served from the cache.');
        self::assertSame(1, $this->drops, 'The actor was dropped once, after the failure.');
    }

    public function testTheOriginalErasureFailureSurvivesAFailingDropAndAFailingLogger(): void
    {
        $cache = new HookedReadCache(new InMemoryReadCache($this->clock));
        $service = $this->build(cache: $cache, logger: new ThrowingLogger());
        $this->issuedOnBoth($service);
        $this->lockSecondScope();
        $cache->onInvalidate = static function (ActorKey $actor): never {
            throw new RuntimeException('the cache drop failed');
        };

        $failure = $this->caught(fn() => $service->eraseActor($this->actor()));

        self::assertInstanceOf(VerificationInfrastructureException::class, $failure, 'Neither the drop nor the logger replaced it.');
        self::assertInstanceOf(PDOException::class, $failure->getPrevious());
    }

    /** The control: `invalidateAllFor` failing on a later scope already dropped the view of the scope it committed. */
    public function testAnInvalidationThatFailsOnALaterScopeDropsTheViewOfTheScopeItInvalidated(): void
    {
        $service = $this->build(cache: $this->counted(new HookedReadCache(new InMemoryReadCache($this->clock))));
        $kept = $this->issuedOnBoth($service);
        $this->lockSecondScope();

        self::assertInstanceOf(VerificationInfrastructureException::class, $this->caught(fn() => $service->invalidateAllFor($this->actor())));

        self::assertSame(FlowStateEnum::Active, $this->stateOf($kept), 'The second scope was not invalidated.');
        self::assertSame(1, $this->drops);
        $this->assertCachedIsFresh($service, $this->email(), 'The invalidated scope is not served from the cache.');
    }

    /**
     * The answer to the first scope's `COMMIT` is lost after the server committed it: the count the invalidation
     * keeps is still zero, yet the scope is invalidated. The view is dropped, the caller gets the original error,
     * and nothing is rerun or continued: the second scope stays as it was.
     */
    public function testALostAnswerAfterTheFirstInvalidationCommittedStillDropsTheView(): void
    {
        $pdo = IntegrationDatabase::connect(FaultingPdo::class);
        self::assertInstanceOf(FaultingPdo::class, $pdo);
        $service = $this->build(pdo: $pdo, cache: $this->counted(new HookedReadCache(new InMemoryReadCache($this->clock))));
        $kept = $this->issuedOnBoth($service);
        $first = $this->liveFlowOf($pdo, 'email_verification');
        $pdo->failCommit(1, true);

        $failure = $this->caught(fn() => $service->invalidateAllFor($this->actor()));

        self::assertSame(PDOException::class, $failure::class, 'The original error, unclassified: its outcome is unknown.');
        self::assertSame('Lost connection while committing.', $failure->getMessage());
        self::assertSame(FlowStateEnum::Invalidated, $this->stateOf($first), 'The server committed the first scope.');
        self::assertSame(FlowStateEnum::Active, $this->stateOf($kept), 'Nothing was rerun or continued after the unknown outcome.');
        $this->assertCachedIsFresh($service, $this->email(), 'The invalidated flow is not served from the cache.');
        self::assertSame(1, $this->drops);
    }

    /** The comparison: a confirmed rollback of the first scope (a lock timeout) changed nothing, and drops nothing. */
    public function testAConfirmedRollbackOfTheFirstScopeDropsNothing(): void
    {
        $service = $this->build(cache: $this->counted(new HookedReadCache(new InMemoryReadCache($this->clock))));
        $this->issuedOnBoth($service);
        $this->holdOneScopeLock($this->intCol($this->scopeRow(), 'id'));
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $failure = $this->caught(fn() => $service->invalidateAllFor($this->actor()));

        self::assertInstanceOf(VerificationInfrastructureException::class, $failure);
        self::assertTrue($failure->isRetryable(), 'Retryable: nothing is left half-done.');
        self::assertSame(0, $this->drops, 'Nothing committed, so the cache keeps its useful entry.');
        $this->assertCachedIsFresh($service, $this->email(), 'The cached view is still the database\'s.');
    }

    /** The commit never reached the server: nothing changed, and the drop the unknown outcome causes is harmless. */
    public function testALostCommitThatDidNotCommitKeepsTheViewsCorrect(): void
    {
        $pdo = IntegrationDatabase::connect(FaultingPdo::class);
        self::assertInstanceOf(FaultingPdo::class, $pdo);
        $service = $this->build(pdo: $pdo, cache: $this->counted(new HookedReadCache(new InMemoryReadCache($this->clock))));
        $this->issuedOnBoth($service);
        $first = $this->liveFlowOf($pdo, 'email_verification');
        $pdo->failCommit(1, false);

        self::assertSame(PDOException::class, $this->caught(fn() => $service->invalidateAllFor($this->actor()))::class);

        self::assertSame(FlowStateEnum::Active, $this->stateOf($first), 'Nothing committed.');
        $this->assertCachedIsFresh($service, $this->email(), 'The view is still live and correct.');
    }

    private function liveFlowOf(PDO $pdo, string $purpose): FlowId
    {
        $statement = $pdo->query(
            'SELECT l.`id` FROM `' . Tables::LEDGER . '` l JOIN `' . Tables::SCOPES . "` s ON s.`id` = l.`scope_id` WHERE s.`purpose` = '" . $purpose . "'",
        );
        self::assertNotFalse($statement);
        $id = $statement->fetchColumn();
        self::assertIsNumeric($id);

        return new FlowId((int) $id);
    }
}
