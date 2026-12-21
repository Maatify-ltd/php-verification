<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Exceptions\Contracts\ApiAwareExceptionInterface;
use Maatify\Exceptions\Enum\ErrorCategoryEnum;
use Maatify\Exceptions\Exception\MaatifyException;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\ActorTypeRequiredException;
use Maatify\Verification\Exception\CapabilityUnavailableException;
use Maatify\Verification\Exception\ConsumptionNotReservedException;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\FlowExhaustedException;
use Maatify\Verification\Exception\FlowIdRequiredException;
use Maatify\Verification\Exception\FlowInvalidatedException;
use Maatify\Verification\Exception\InvalidIdentifierException;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\ReleaseNotAllowedException;
use Maatify\Verification\Exception\ReservationExpiredException;
use Maatify\Verification\Exception\RetentionTooShortException;
use Maatify\Verification\Exception\ReservationSupersededException;
use Maatify\Verification\Exception\UnsupportedOperationException;
use Maatify\Verification\Exception\UnsupportedPolicyException;
use Maatify\Verification\Exception\VerificationAttemptsExhaustedException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Exception\VerificationCodeExpiredException;
use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationInternalException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Exception\ScopeVanishedException;
use PHPUnit\Framework\TestCase;

/**
 * Every exception is semantic, belongs to the Maatify hierarchy and carries its own status.
 */
final class ExceptionsTest extends TestCase
{
    /** @var array<class-string<MaatifyException>, array{category: ErrorCategoryEnum, status: int}> */
    private const EXPECTED = [
        ActorTypeRequiredException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        InvalidIdentifierException::class => ['category' => ErrorCategoryEnum::VALIDATION, 'status' => 400],
        InvalidPolicyException::class => ['category' => ErrorCategoryEnum::VALIDATION, 'status' => 400],
        UnsupportedPolicyException::class => ['category' => ErrorCategoryEnum::UNSUPPORTED, 'status' => 409],
        PolicyNotRegisteredException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        InvalidVerificationCodeException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        VerificationCodeExpiredException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        VerificationAttemptsExhaustedException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        FlowIdRequiredException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        ReleaseNotAllowedException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        ActiveTransactionException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        NoActiveTransactionException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        ReservationSupersededException::class => ['category' => ErrorCategoryEnum::CONFLICT, 'status' => 409],
        ReservationExpiredException::class => ['category' => ErrorCategoryEnum::CONFLICT, 'status' => 409],
        RetentionTooShortException::class => ['category' => ErrorCategoryEnum::BUSINESS_RULE, 'status' => 422],
        FlowInvalidatedException::class => ['category' => ErrorCategoryEnum::CONFLICT, 'status' => 409],
        FlowExhaustedException::class => ['category' => ErrorCategoryEnum::CONFLICT, 'status' => 409],
        FlowAlreadyMaterializedException::class => ['category' => ErrorCategoryEnum::CONFLICT, 'status' => 409],
        VerificationKeyUnavailableException::class => ['category' => ErrorCategoryEnum::SYSTEM, 'status' => 503],
        VerificationInfrastructureException::class => ['category' => ErrorCategoryEnum::SYSTEM, 'status' => 503],
        ConsumptionNotReservedException::class => ['category' => ErrorCategoryEnum::CONFLICT, 'status' => 409],
        InvalidValueException::class => ['category' => ErrorCategoryEnum::VALIDATION, 'status' => 400],
        UnsupportedOperationException::class => ['category' => ErrorCategoryEnum::UNSUPPORTED, 'status' => 409],
        CapabilityUnavailableException::class => ['category' => ErrorCategoryEnum::UNSUPPORTED, 'status' => 409],
        VerificationInternalException::class => ['category' => ErrorCategoryEnum::SYSTEM, 'status' => 500],
    ];

    public function testEveryExceptionIsInTheMaatifyHierarchyAndTheLibraryFamily(): void
    {
        $exceptions = [new VerificationRateLimitedException(5), new VerificationBudgetExhaustedException(5)];

        foreach (array_keys(self::EXPECTED) as $class) {
            $exceptions[] = new $class();
        }

        foreach ($exceptions as $exception) {
            self::assertInstanceOf(MaatifyException::class, $exception, $exception::class);
            self::assertInstanceOf(ApiAwareExceptionInterface::class, $exception, $exception::class);
            self::assertInstanceOf(VerificationExceptionInterface::class, $exception, $exception::class);
        }
    }

    public function testCategoryAndStatusComeFromTheMaatifyHierarchy(): void
    {
        foreach (self::EXPECTED as $class => $expected) {
            $exception = new $class();

            self::assertSame($expected['category'], $exception->getCategory(), $class);
            self::assertSame($expected['status'], $exception->getHttpStatus(), $class);
        }
    }

    public function testEveryExceptionFileOfTheSourceTreeIsCovered(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/src/Exception/*.php');
        self::assertIsArray($files);

        $declared = [];
        foreach ($files as $file) {
            $declared[] = 'Maatify\\Verification\\Exception\\' . basename($file, '.php');
        }

        $covered = array_merge(
            array_keys(self::EXPECTED),
            [
                VerificationRateLimitedException::class,
                VerificationBudgetExhaustedException::class,
                VerificationExceptionInterface::class,
                ScopeVanishedException::class,
            ],
        );

        sort($declared);
        sort($covered);
        self::assertSame($covered, $declared, 'A new exception must be added to this test with its category and status.');
    }

    public function testRateLimitExceptionsCarryRetryAfterAndNeverNegative(): void
    {
        $limited = new VerificationRateLimitedException(30);
        self::assertSame(30, $limited->retryAfterSeconds);
        self::assertSame(['retry_after_seconds' => 30], $limited->getMeta());
        self::assertSame(429, $limited->getHttpStatus());
        self::assertTrue($limited->isRetryable());

        $budget = new VerificationBudgetExhaustedException(-9);
        self::assertSame(0, $budget->retryAfterSeconds);
        self::assertSame(['retry_after_seconds' => 0], $budget->getMeta());
        self::assertInstanceOf(VerificationRateLimitedException::class, $budget);
    }

    public function testInfrastructureAndMisuseExceptionsAreNotMarkedSafeToShow(): void
    {
        foreach ([
            new VerificationKeyUnavailableException(),
            new VerificationInfrastructureException(),
            new ActiveTransactionException(),
            new NoActiveTransactionException(),
            new PolicyNotRegisteredException(),
        ] as $exception) {
            self::assertFalse($exception->isSafe(), $exception::class);
        }

        self::assertTrue((new InvalidVerificationCodeException())->isSafe());
        self::assertTrue((new VerificationKeyUnavailableException())->isRetryable());
        self::assertInstanceOf(VerificationInfrastructureException::class, new VerificationKeyUnavailableException());
    }

    /**
     * Retryable is a classification (D2): only the infrastructure failures that are an operational condition say so;
     * a defect, a refusal or a reply the library does not accept never does.
     */
    public function testOnlyAClassifiedOperationalConditionIsRetryable(): void
    {
        self::assertTrue((new VerificationInfrastructureException())->isRetryable());
        self::assertFalse(VerificationInfrastructureException::permanent('an unexpected reply')->isRetryable());
        self::assertSame(503, VerificationInfrastructureException::permanent('an unexpected reply')->getHttpStatus());

        foreach ([new VerificationInternalException(), new InvalidValueException(), new UnsupportedOperationException(), new CapabilityUnavailableException()] as $exception) {
            self::assertFalse($exception->isRetryable(), $exception::class);
        }
    }

    public function testThePermanentFactoryKeepsTheCause(): void
    {
        $cause = new \RuntimeException('the client library said so');
        $exception = VerificationInfrastructureException::permanent('The Redis command failed.', $cause);

        self::assertSame($cause, $exception->getPrevious());
        self::assertStringNotContainsString('the client library', $exception->getMessage());
    }

    /** The purge-race signal is internal, but it is a library failure like every other: in the family, retryable. */
    public function testTheScopeVanishedSignalIsAFamilyMemberAndRetryable(): void
    {
        $signal = new ScopeVanishedException();

        self::assertInstanceOf(VerificationExceptionInterface::class, $signal);
        self::assertInstanceOf(MaatifyException::class, $signal);
        self::assertSame(ErrorCategoryEnum::CONFLICT, $signal->getCategory());
        self::assertSame(409, $signal->getHttpStatus());
        self::assertTrue($signal->isRetryable());
    }

    /** A key that is wrong as configured is not an outage: a rerun cannot fix it. */
    public function testAKeyInvalidAsConfiguredIsNotRetryableWhileAnUnavailableOneIs(): void
    {
        self::assertTrue((new VerificationKeyUnavailableException('the key store did not answer'))->isRetryable());

        $invalid = VerificationKeyUnavailableException::invalid('too short');
        self::assertFalse($invalid->isRetryable());
        self::assertInstanceOf(VerificationInfrastructureException::class, $invalid);
        self::assertSame(503, $invalid->getHttpStatus());
    }
}
