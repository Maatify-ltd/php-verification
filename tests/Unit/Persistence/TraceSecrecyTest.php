<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Persistence;

use Closure;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Repository\Pdo\Column;
use Maatify\Verification\Repository\Pdo\FlowRepository;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use Throwable;

/**
 * Scope of the guarantee. Checked here: when the library's own persistence/engine functions that receive a stored row
 * or an issued code raise, those frames do not carry the secret in their arguments, with trace arguments forced on.
 * Not claimed: the consumer's own frames. A secret the consumer passes into a public method (for example a code
 * submitted for verification) appears in the consumer's trace exactly as far as the consumer's
 * `zend.exception_ignore_args` setting allows; the library cannot change that and this test does not cover it.
 *
 * A storage fault raised while reading a row must not carry the row's secret columns (the stored fingerprint,
 * the reservation token) into the exception trace. PHP keeps trace arguments unless `zend.exception_ignore_args`
 * is On, which is the production default but not a guarantee a library may rely on; `#[SensitiveParameter]` is
 * what keeps the values out regardless of that setting.
 */
final class TraceSecrecyTest extends TestCase
{
    private const string SECRET = 'SECRET-COLUMN-VALUE-0123456789';

    /** Runs the callable with trace arguments kept, restoring the setting whatever happens. */
    private static function caught(Closure $operation): Throwable
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $operation();
        } catch (Throwable $thrown) {
            return $thrown;
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        self::fail('The operation was expected to throw.');
    }

    private const string LIBRARY = 'Maatify\\Verification\\';
    private const string TESTS = 'Maatify\\Verification\\Tests\\';

    /**
     * Whether a library frame holds the needle. Library closures are inspected like any other library frame; only
     * frames of the test namespace (the fixtures that legitimately hold the row) are excluded, by class, not by name.
     */
    private static function traceHolds(Throwable $thrown, string $needle, string $frameNamespace = self::LIBRARY): bool
    {
        foreach ($thrown->getTrace() as $frame) {
            $class = $frame['class'] ?? '';

            if ($frameNamespace === self::LIBRARY && str_starts_with($class, self::TESTS)) {
                continue;
            }

            if (str_starts_with($class, $frameNamespace) && self::contains($frame['args'] ?? [], $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function contains(mixed $value, string $needle): bool
    {
        if (is_string($value)) {
            return str_contains($value, $needle);
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::contains($item, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<string, array{0: Closure}> */
    public static function columnReads(): array
    {
        $row = ['bad' => ['not-a-scalar'], 'consume_token' => self::SECRET, 'fingerprint' => self::SECRET];

        return [
            'int' => [static fn() => Column::int($row, 'bad')],
            'nullableInt' => [static fn() => Column::nullableInt($row, 'bad')],
            'string' => [static fn() => Column::string($row, 'bad')],
            'nullableString' => [static fn() => Column::nullableString($row, 'bad')],
            'time' => [static fn() => Column::time($row, 'bad')],
            'nullableTime' => [static fn() => Column::nullableTime($row, 'bad')],
            'missing' => [static fn() => Column::int($row, 'absent')],
            'row shape' => [static fn() => Column::row(self::SECRET)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('columnReads')]
    public function testAColumnFaultKeepsTheRowOutOfTheTrace(Closure $read): void
    {
        $thrown = self::caught($read);

        self::assertFalse(self::traceHolds($thrown, self::SECRET), 'A stored secret reached the exception trace.');
    }

    public function testAFlowRowFaultKeepsTheReservationTokenOutOfTheTrace(): void
    {
        $repository = (new \ReflectionClass(FlowRepository::class))->newInstanceWithoutConstructor();
        $hydrate = new ReflectionMethod(FlowRepository::class, 'hydrate');
        $row = ['id' => 'not-a-number', 'consume_token' => self::SECRET];

        $thrown = self::caught(static fn() => $hydrate->invoke($repository, $row));

        self::assertContains('hydrate', array_column($thrown->getTrace(), 'function'), 'The fault must come through FlowRepository::hydrate.');

        self::assertFalse(self::traceHolds($thrown, self::SECRET), 'The reservation token reached the exception trace.');
    }

    public function testThePrivateReleaseStepHidesTheIssuedCodeFromTheTrace(): void
    {
        $parameter = (new ReflectionMethod(CoreVerificationService::class, 'releaseUnderLock'))->getParameters()[0];

        self::assertNotSame([], $parameter->getAttributes(SensitiveParameter::class), 'releaseUnderLock receives the issued code and must hide it from traces.');
    }

    /** Negative control: the detector does see a secret that a frame holds without the attribute. */
    public function testTheDetectorFindsASecretAFrameDoesHold(): void
    {
        $leaky = static function (string $secret): never {
            throw new \RuntimeException('leaky');
        };
        $thrown = self::caught(static fn() => $leaky(self::SECRET));

        self::assertTrue(self::traceHolds($thrown, self::SECRET, self::TESTS));
        self::assertFalse(self::traceHolds($thrown, self::SECRET), 'Test-namespace frames must be excluded from the library check.');
    }
}
