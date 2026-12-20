<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Persistence;

use Closure;
use Maatify\Verification\Engine\CoreVerificationService;
use Maatify\Verification\Persistence\Column;
use Maatify\Verification\Persistence\FlowRepository;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use Throwable;

/**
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

    private static function traceHolds(Throwable $thrown, string $needle): bool
    {
        foreach ($thrown->getTrace() as $frame) {
            $class = $frame['class'] ?? '';

            // The test's own closures are not library frames and legitimately hold the fixture row.
            if (str_contains($frame['function'], '{closure')) {
                continue;
            }

            if (str_starts_with($class, 'Maatify\\Verification\\') && self::contains($frame['args'] ?? [], $needle)) {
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
        $hydrate = Closure::bind(
            fn(array $row) => $this->hydrate($row),
            $repository,
            FlowRepository::class,
        );
        $row = ['id' => 'not-a-number', 'consume_token' => self::SECRET];

        $thrown = self::caught(static fn() => $hydrate($row));

        self::assertFalse(self::traceHolds($thrown, self::SECRET), 'The reservation token reached the exception trace.');
    }

    public function testThePrivateReleaseStepHidesTheIssuedCodeFromTheTrace(): void
    {
        $parameter = (new ReflectionMethod(CoreVerificationService::class, 'releaseUnderLock'))->getParameters()[0];

        self::assertNotSame([], $parameter->getAttributes(SensitiveParameter::class), 'releaseUnderLock receives the issued code and must hide it from traces.');
    }
}
