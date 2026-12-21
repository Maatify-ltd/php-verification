<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Exception\UnsupportedOperationException;
use DateTimeImmutable;
use Maatify\Verification\Enum\CodeKind;
use Maatify\Verification\Enum\ErasureStatus;
use Maatify\Verification\Result\AlreadyActive;
use Maatify\Verification\Result\ConsumeReservation;
use Maatify\Verification\Result\CooldownActive;
use Maatify\Verification\Result\ErasureReport;
use Maatify\Verification\Result\FlowView;
use Maatify\Verification\Result\Issued;
use Maatify\Verification\Result\IssuedCode;
use Maatify\Verification\Result\InvalidationReport;
use Maatify\Verification\Result\IssueOutcome;
use Maatify\Verification\Result\LiveFlow;
use Maatify\Verification\Result\Started;
use Maatify\Verification\Result\StartOutcome;
use Maatify\Verification\Result\VerificationSuccess;
use Maatify\Verification\Value\FlowId;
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
            CodeKind::Otp,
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
                self::refuses(static fn() => new IssuedCode(new FlowId(1), $code, CodeKind::Otp, new DateTimeImmutable(), $fingerprint)),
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

        self::assertFalse((new VerificationSuccess(new FlowId(3)))->isReserved());
        self::assertTrue((new VerificationSuccess(new FlowId(3), $reservation))->isReserved());
    }

    public function testStartAndIssueOutcomesAreClosedSetsSharingTheRefusals(): void
    {
        $started = new Started(new FlowId(1), new DateTimeImmutable());
        $issued = new Issued(self::issued());
        $cooldown = new CooldownActive(30);
        $already = new AlreadyActive();

        self::assertInstanceOf(StartOutcome::class, $started);
        self::assertArrayNotHasKey(IssueOutcome::class, class_implements($started));
        self::assertInstanceOf(IssueOutcome::class, $issued);
        self::assertArrayNotHasKey(StartOutcome::class, class_implements($issued));
        foreach ([$cooldown, $already] as $refusal) {
            self::assertInstanceOf(StartOutcome::class, $refusal);
            self::assertInstanceOf(IssueOutcome::class, $refusal);
        }
    }

    public function testCooldownNeverReportsANegativeWait(): void
    {
        self::assertSame(0, (new CooldownActive(-5))->retryAfterSeconds);
        self::assertSame(42, (new CooldownActive(42))->retryAfterSeconds);
    }

    public function testFlowViewIsEligibilityNeutralByShape(): void
    {
        $class = new ReflectionClass(FlowView::class);
        $properties = array_map(static fn(\ReflectionProperty $property): string => $property->getName(), $class->getProperties());
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), $class->getMethods());
        $liveFlow = array_map(
            static fn(\ReflectionProperty $property): string => $property->getName(),
            (new ReflectionClass(LiveFlow::class))->getProperties(),
        );

        self::assertSame(['liveFlows', 'exhausted', 'nextStartAllowedAt'], $properties);
        self::assertSame(['__construct', 'isLive'], $methods);
        self::assertSame(['flowId', 'expiresAt', 'flowAttemptsRemaining'], $liveFlow);
        self::assertSame([], $class->getConstants(), 'FlowView and LiveFlow must not gain anything that reveals a code.');
    }

    public function testFlowViewHoldsTheLiveFlowsAsAListOfAtMostOne(): void
    {
        $now = new DateTimeImmutable();
        $flow = new LiveFlow(new FlowId(2), $now, 4);

        self::assertFalse((new FlowView([], false, $now))->isLive());
        self::assertTrue((new FlowView([$flow], false, null))->isLive());
        self::assertTrue(self::refuses(static fn() => new FlowView([$flow, $flow], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowView(['not-a-live-flow'], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowView([new \stdClass()], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowView([7 => $flow], false, null)));
        self::assertTrue(self::refuses(static fn() => new FlowView(['a' => $flow], false, null)));
        self::assertSame([$flow], (new FlowView([$flow], false, null))->liveFlows);
        self::assertTrue(self::refuses(static fn() => new LiveFlow(new FlowId(2), $now, -1)));
    }

    public function testInvalidationReport(): void
    {
        self::assertSame(2, (new InvalidationReport(2))->flowsInvalidated);
        self::assertFalse((new InvalidationReport(0))->cacheCleanupFailed);
        self::assertTrue((new InvalidationReport(1, true))->cacheCleanupFailed);
        self::assertTrue(self::refuses(static fn() => new InvalidationReport(-1)));
    }

    public function testRefusalsMayNameTheCurrentFlow(): void
    {
        self::assertNull((new AlreadyActive())->currentFlowId);
        self::assertSame(5, (new AlreadyActive(new FlowId(5)))->currentFlowId?->value);
        self::assertSame(5, (new CooldownActive(10, new FlowId(5)))->currentFlowId?->value);
        self::assertNull((new CooldownActive(10))->currentFlowId);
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
        $clear = [ErasureStatus::Erased, ErasureStatus::NotApplicable];
        $unclear = [ErasureStatus::NotErasable, ErasureStatus::Failed];

        foreach ($clear as $database) {
            foreach ($clear as $cache) {
                foreach ($clear as $throttle) {
                    self::assertTrue((new ErasureReport($database, $cache, $throttle))->isComplete());
                }
            }
        }

        foreach ($unclear as $bad) {
            self::assertFalse((new ErasureReport($bad, ErasureStatus::Erased, ErasureStatus::Erased))->isComplete());
            self::assertFalse((new ErasureReport(ErasureStatus::Erased, $bad, ErasureStatus::Erased))->isComplete());
            self::assertFalse((new ErasureReport(ErasureStatus::Erased, ErasureStatus::Erased, $bad))->isComplete());
        }
    }
}
