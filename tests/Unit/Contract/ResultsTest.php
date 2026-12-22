<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Exception\UnsupportedOperationException;
use DateTimeImmutable;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\ErasureReportDTO;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\DTO\InvalidationReportDTO;
use Maatify\Verification\DTO\IssueOutcomeInterface;
use Maatify\Verification\DTO\LatestFlowDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\DTO\StartOutcomeInterface;
use Maatify\Verification\DTO\VerificationSuccessDTO;
use Maatify\Verification\ValueObject\FlowId;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ResultsTest extends TestCase
{
    private const SECRET = 'S3CR3T-RAW-CODE-482913';
    private const TOKEN = 'RESERVATION-TOKEN-7731';

    private static function refuses(callable $build): bool
    {
        try {
            $build();
        } catch (VerificationExceptionInterface) {
            return true;
        }

        return false;
    }

    private static function issued(): IssuedCode
    {
        return new IssuedCode(
            new FlowId(9),
            self::SECRET,
            CodeKindEnum::Otp,
            new DateTimeImmutable('2026-12-18T10:00:00+00:00'),
            'fp-abc123',
        );
    }

    public function testIssuedCodeRevealsTheSecretOnlyOnRequest(): void
    {
        self::assertSame(self::SECRET, self::issued()->reveal());
        self::assertSame('fp-abc123', self::issued()->fingerprint());
    }

    public function testIssuedCodeNeverLeaksThroughDebugOutputJsonOrSerialization(): void
    {
        $issued = self::issued();

        ob_start();
        var_dump($issued);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString(self::SECRET, $dump);
        self::assertStringNotContainsString('fp-abc123', $dump);
        self::assertStringContainsString('[redacted]', $dump);
        self::assertStringNotContainsString(self::SECRET, print_r($issued, true));
        self::assertStringNotContainsString('fp-abc123', print_r($issued, true));
        self::assertStringNotContainsString('fp-abc123', (string) json_encode($issued));
        self::assertSame('{"flowId":{"value":9},"kind":"otp","expiresAt":{"date":"2026-12-18 10:00:00.000000","timezone_type":1,"timezone":"+00:00"}}', json_encode($issued));
        self::assertFalse((new ReflectionClass(IssuedCode::class))->implementsInterface(\Stringable::class));
    }

    public function testIssuedCodeCannotBeSerializedOrRestored(): void
    {
        self::assertTrue(self::refuses(static fn() => serialize(self::issued())), 'An issued code was serialized.');

        $this->expectException(UnsupportedOperationException::class);
        (new ReflectionClass(IssuedCode::class))->newInstanceWithoutConstructor()->__unserialize([]);
    }

    public function testIssuedCodeNeedsASecretAndAFingerprint(): void
    {
        foreach ([['', 'fp'], ['code', '']] as [$code, $fingerprint]) {
            self::assertTrue(
                self::refuses(static fn() => new IssuedCode(new FlowId(1), $code, CodeKindEnum::Otp, new DateTimeImmutable(), $fingerprint)),
                'An incomplete issued code was accepted.',
            );
        }
    }

    public function testConsumeReservationKeepsItsTokenOutOfDebugAndSerialization(): void
    {
        $reservation = new ConsumeReservation(new FlowId(3), self::TOKEN, new DateTimeImmutable('2026-12-18T10:05:00+00:00'));

        self::assertSame(self::TOKEN, $reservation->token());

        ob_start();
        var_dump($reservation);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString(self::TOKEN, $dump);
        self::assertStringNotContainsString(self::TOKEN, print_r($reservation, true));
        self::assertStringNotContainsString(self::TOKEN, (string) json_encode($reservation));

        $this->expectException(UnsupportedOperationException::class);
        serialize($reservation);
    }

    public function testConsumeReservationNeedsAToken(): void
    {
        $this->expectException(InvalidValueException::class);
        new ConsumeReservation(new FlowId(3), '', new DateTimeImmutable());
    }

    public function testVerificationSuccessSaysWhetherConsumptionIsPending(): void
    {
        $reservation = new ConsumeReservation(new FlowId(3), self::TOKEN, new DateTimeImmutable());

        self::assertFalse((new VerificationSuccessDTO(new FlowId(3)))->isReserved());
        self::assertTrue((new VerificationSuccessDTO(new FlowId(3), $reservation))->isReserved());
    }

    public function testStartAndIssueOutcomesAreClosedSetsSharingTheRefusals(): void
    {
        $started = new StartedDTO(new FlowId(1), new DateTimeImmutable());
        $issued = new IssuedDTO(self::issued());
        $cooldown = new CooldownActiveDTO(30);
        $already = new AlreadyActiveDTO();

        self::assertInstanceOf(StartOutcomeInterface::class, $started);
        self::assertArrayNotHasKey(IssueOutcomeInterface::class, class_implements($started));
        self::assertInstanceOf(IssueOutcomeInterface::class, $issued);
        self::assertArrayNotHasKey(StartOutcomeInterface::class, class_implements($issued));
        foreach ([$cooldown, $already] as $refusal) {
            self::assertInstanceOf(StartOutcomeInterface::class, $refusal);
            self::assertInstanceOf(IssueOutcomeInterface::class, $refusal);
        }
    }

    public function testCooldownNeverReportsANegativeWait(): void
    {
        self::assertSame(0, (new CooldownActiveDTO(-5))->retryAfterSeconds);
        self::assertSame(42, (new CooldownActiveDTO(42))->retryAfterSeconds);
    }

    public function testFlowViewIsEligibilityNeutralByShape(): void
    {
        $class = new ReflectionClass(FlowViewDTO::class);
        $properties = array_map(static fn(\ReflectionProperty $property): string => $property->getName(), $class->getProperties());
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), $class->getMethods());
        $liveFlow = array_map(
            static fn(\ReflectionProperty $property): string => $property->getName(),
            (new ReflectionClass(LiveFlowDTO::class))->getProperties(),
        );

        self::assertSame(['liveFlows', 'exhausted', 'nextStartAllowedAt'], $properties);
        self::assertSame(['__construct', 'isLive', 'getIterator', 'jsonSerialize'], $methods, 'Only the iteration over the live flows and the JSON of the same public data were added.');
        self::assertSame(['flowId', 'expiresAt', 'flowAttemptsRemaining'], $liveFlow);
        self::assertSame([], $class->getConstants(), 'FlowView and LiveFlow must not gain anything that reveals a code.');
    }

    public function testFlowViewHoldsTheLiveFlowsAsAListOfAtMostOne(): void
    {
        $now = new DateTimeImmutable();
        $flow = new LiveFlowDTO(new FlowId(2), $now, 4);

        self::assertFalse((new FlowViewDTO([], false, $now))->isLive());
        self::assertTrue((new FlowViewDTO([$flow], false, null))->isLive());
        self::assertTrue(self::refuses(static fn() => new FlowViewDTO([$flow, $flow], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowViewDTO(['not-a-live-flow'], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowViewDTO([new \stdClass()], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowViewDTO([7 => $flow], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowViewDTO(['a' => $flow], false, null)));
        self::assertSame([$flow], (new FlowViewDTO([$flow], false, null))->liveFlows);
        self::assertTrue(self::refuses(static fn() => new LiveFlowDTO(new FlowId(2), $now, -1)));
    }

    /** The shape is the guarantee: no state, no reason for the end and nothing about a code or a reservation. */
    public function testLatestFlowIsEligibilityNeutralByShape(): void
    {
        $class = new ReflectionClass(LatestFlowDTO::class);

        self::assertSame(
            ['exhausted', 'flowId', 'startedAt', 'expiresAt', 'flowAttemptsRemaining', 'live'],
            array_map(static fn(\ReflectionProperty $property): string => $property->getName(), $class->getProperties()),
        );
        self::assertSame(
            ['__construct', 'jsonSerialize'],
            array_map(static fn(\ReflectionMethod $method): string => $method->getName(), $class->getMethods()),
        );
        self::assertSame([], $class->getConstants());
    }

    public function testLatestFlowIsExhaustedOnlyWhenNoAttemptIsLeft(): void
    {
        $now = new DateTimeImmutable();
        $make = static fn(int $remaining, bool $live): LatestFlowDTO => new LatestFlowDTO(new FlowId(2), $now, $now->modify('+600 seconds'), $remaining, $live);

        self::assertTrue($make(0, false)->exhausted);
        self::assertFalse($make(1, false)->exhausted, 'A flow that ended with attempts left did not run out of them.');
        self::assertFalse($make(1, true)->exhausted);
        self::assertTrue(self::refuses(static fn() => $make(-1, false)));
    }

    public function testInvalidationReport(): void
    {
        self::assertSame(2, (new InvalidationReportDTO(2))->flowsInvalidated);
        self::assertFalse((new InvalidationReportDTO(0))->cacheCleanupFailed);
        self::assertTrue((new InvalidationReportDTO(1, true))->cacheCleanupFailed);
        self::assertTrue(self::refuses(static fn() => new InvalidationReportDTO(-1)));
    }

    public function testRefusalsMayNameTheCurrentFlow(): void
    {
        self::assertNull((new AlreadyActiveDTO())->currentFlowId);
        self::assertSame(5, (new AlreadyActiveDTO(new FlowId(5)))->currentFlowId?->value);
        self::assertSame(5, (new CooldownActiveDTO(10, new FlowId(5)))->currentFlowId?->value);
        self::assertNull((new CooldownActiveDTO(10))->currentFlowId);
    }

    public function testSecretCarryingConstructorsMarkTheirSecretsSensitive(): void
    {
        foreach ([[IssuedCode::class, ['code', 'fingerprint']], [ConsumeReservation::class, ['token']]] as [$class, $names]) {
            $parameters = (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [];
            $sensitive = [];
            foreach ($parameters as $parameter) {
                if ($parameter->getAttributes(\SensitiveParameter::class) !== []) {
                    $sensitive[] = $parameter->getName();
                }
            }
            self::assertSame($names, $sensitive, $class);
        }
    }

    public function testErasureIsCompleteOnlyWhenEveryComponentIsClear(): void
    {
        $clear = [ErasureStatusEnum::Erased, ErasureStatusEnum::NotApplicable];
        $unclear = [ErasureStatusEnum::NotErasable, ErasureStatusEnum::Failed];

        foreach ($clear as $database) {
            foreach ($clear as $cache) {
                foreach ($clear as $throttle) {
                    self::assertTrue((new ErasureReportDTO($database, $cache, $throttle))->isComplete());
                }
            }
        }

        foreach ($unclear as $bad) {
            self::assertFalse((new ErasureReportDTO($bad, ErasureStatusEnum::Erased, ErasureStatusEnum::Erased))->isComplete());
            self::assertFalse((new ErasureReportDTO(ErasureStatusEnum::Erased, $bad, ErasureStatusEnum::Erased))->isComplete());
            self::assertFalse((new ErasureReportDTO(ErasureStatusEnum::Erased, ErasureStatusEnum::Erased, $bad))->isComplete());
        }
    }
}
