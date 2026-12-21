<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\DTO\VerificationSuccessDTO;
use Maatify\Verification\Tests\Support\CollectingLogger;
use Maatify\Verification\Tests\Support\DefectiveReadCache;
use Maatify\Verification\Tests\Support\ThrowingLogger;
use Throwable;

/**
 * The cache is dropped after a write is final, often in a `finally`. Whatever the cache does there (an outage, or a
 * defect of its own) must neither replace the error being propagated nor turn a committed result into an exception.
 */
final class CacheCleanupIsolationTest extends EngineTestCase
{
    public function testACommittedVerificationIsStillReturnedWhenTheCacheDropFails(): void
    {
        $logger = new CollectingLogger();
        $service = $this->build(cache: new DefectiveReadCache(), logger: $logger);
        $outcome = $service->issue($this->actor(), $this->email());
        self::assertInstanceOf(\Maatify\Verification\DTO\IssuedDTO::class, $outcome);

        $success = $service->verify($this->actor(), $this->email(), $outcome->code->reveal());

        self::assertInstanceOf(VerificationSuccessDTO::class, $success, 'The code was consumed; the cache cannot take that result away.');
        self::assertContains('error: Could not drop the cached views of an actor; the cache lifetime bounds the staleness.', $logger->lines);
    }

    public function testThePrimaryRefusalSurvivesAFailingCacheDrop(): void
    {
        $service = $this->build(cache: new DefectiveReadCache());
        $outcome = $service->issue($this->actor(), $this->email());
        self::assertInstanceOf(\Maatify\Verification\DTO\IssuedDTO::class, $outcome);
        $wrong = $outcome->code->reveal() === '000000' ? '000001' : '000000';

        $thrown = $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $wrong));

        self::assertSame(InvalidVerificationCodeException::class, $thrown, 'The caller sees the refusal, not the cache defect.');
    }

    public function testThePrimaryFailureOfAnIssueSurvivesAFailingCacheDrop(): void
    {
        $keys = new class implements HashKeyProviderInterface {
            public function currentKeyVersion(): int
            {
                return 1;
            }

            public function masterKey(int $keyVersion): string
            {
                throw new VerificationKeyUnavailableException('The key is not available.');
            }
        };
        $service = $this->build(keys: $keys, cache: new DefectiveReadCache());

        $thrown = $this->thrown(fn() => $service->issue($this->actor(), $this->email()));

        self::assertSame(VerificationKeyUnavailableException::class, $thrown);
    }

    public function testInvalidationAndErasureReportAFailedCacheInsteadOfRaising(): void
    {
        $service = $this->build(cache: new DefectiveReadCache());
        $service->startFlow($this->actor(), $this->email());

        $report = $service->invalidateAllFor($this->actor());
        self::assertTrue($report->cacheCleanupFailed);

        $erased = $service->eraseActor($this->actor());
        self::assertSame(ErasureStatusEnum::Failed, $erased->cache);
    }

    public function testAnOutageIsStillOnlyAWarning(): void
    {
        $logger = new CollectingLogger();
        $service = $this->build(cache: new \Maatify\Verification\Tests\Support\BrokenReadCache(), logger: $logger);

        $service->startFlow($this->actor(), $this->email());

        self::assertContains('warning: Could not drop the cached views of an actor; the cache lifetime bounds the staleness.', $logger->lines);
        self::assertNotContains('error: Could not drop the cached views of an actor; the cache lifetime bounds the staleness.', $logger->lines);
    }

    public function testACommittedVerificationAndThePrimaryRefusalSurviveALoggerThatThrows(): void
    {
        $logger = new ThrowingLogger();
        $service = $this->build(cache: new DefectiveReadCache(), logger: $logger);
        $outcome = $service->issue($this->actor(), $this->email());
        self::assertInstanceOf(\Maatify\Verification\DTO\IssuedDTO::class, $outcome);
        $code = $outcome->code->reveal();
        $wrong = $code === '000000' ? '000001' : '000000';

        self::assertSame(InvalidVerificationCodeException::class, $this->thrown(fn() => $service->verify($this->actor(), $this->email(), $wrong)));
        self::assertInstanceOf(VerificationSuccessDTO::class, $service->verify($this->actor(), $this->email(), $code));
        self::assertGreaterThan(0, $logger->calls, 'The logger was really reached and really threw.');
    }

    public function testAnIssueFailureAndARetryableClassificationSurviveALoggerThatThrows(): void
    {
        $keys = new class implements HashKeyProviderInterface {
            public function currentKeyVersion(): int
            {
                return 1;
            }

            public function masterKey(int $keyVersion): string
            {
                throw new VerificationKeyUnavailableException('The key is not available.');
            }
        };
        $service = $this->build(keys: $keys, cache: new DefectiveReadCache(), logger: new ThrowingLogger());
        self::assertSame(VerificationKeyUnavailableException::class, $this->thrown(fn() => $service->issue($this->actor(), $this->email())));

        $this->started('43');
        $holder = $this->holdScopeLocks();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $locked = $this->build(logger: new ThrowingLogger());
        $thrown = $this->thrown(fn() => $locked->startFlow($this->actor('43'), $this->email()));
        $holder->rollBack();

        self::assertSame(\Maatify\Verification\Exception\VerificationInfrastructureException::class, $thrown, 'The classification is not replaced by the logger failure.');
    }
}
