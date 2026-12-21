<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Factory;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Service\PurgeExpiredCodes;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\StaticKeys;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class VerificationFactoryTest extends TestCase
{
    private static function pdo(int $mode = PDO::ERRMODE_EXCEPTION): PDO
    {
        $pdo = self::createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn($mode);

        return $pdo;
    }

    public function testItBuildsBothServicesFromOnePdo(): void
    {
        $registry = new VerificationPolicyRegistry([Policies::email()]);
        $clock = MutableClock::at('2026-01-01 00:00:00');

        self::assertInstanceOf(CoreVerificationService::class, VerificationFactory::fromPdo(self::pdo(), $registry, StaticKeys::single(), $clock));
        self::assertInstanceOf(PurgeExpiredCodes::class, VerificationFactory::purgeFromPdo(self::pdo(), $registry, $clock));
    }

    public function testEveryCollaboratorIsBuiltOnTheSameConnection(): void
    {
        $pdo = self::pdo();
        $service = VerificationFactory::fromPdo($pdo, new VerificationPolicyRegistry([Policies::email()]), StaticKeys::single(), MutableClock::at('2026-01-01 00:00:00'));

        $seen = [];
        $collect = static function (object $object) use (&$collect, &$seen, $pdo): void {
            foreach ((new ReflectionClass($object))->getProperties() as $property) {
                $value = $property->getValue($object);

                if ($value instanceof PDO) {
                    $seen[] = $value === $pdo;
                } elseif (is_object($value) && str_starts_with($value::class, 'Maatify\\Verification\\') && !$value instanceof \UnitEnum) {
                    $collect($value);
                }
            }
        };
        $collect($service);

        self::assertNotSame([], $seen);
        self::assertNotContains(false, $seen, 'A collaborator holds a connection other than the one given.');
        self::assertGreaterThanOrEqual(5, count($seen), 'Service, three repositories and the throttle each hold the connection.');
    }

    public function testItRefusesAConnectionNotInExceptionMode(): void
    {
        $registry = new VerificationPolicyRegistry([Policies::email()]);
        $this->expectException(InvalidValueException::class);
        VerificationFactory::fromPdo(self::pdo(PDO::ERRMODE_SILENT), $registry, StaticKeys::single(), MutableClock::at('2026-01-01 00:00:00'));
    }

    public function testItRefusesOutOfRangeOptions(): void
    {
        $registry = new VerificationPolicyRegistry([Policies::email()]);
        $clock = MutableClock::at('2026-01-01 00:00:00');

        $cases = [
            'ttl 0' => static fn() => VerificationFactory::fromPdo(self::pdo(), $registry, StaticKeys::single(), $clock, readCacheTtlSeconds: 0),
            'ttl too long' => static fn() => VerificationFactory::fromPdo(self::pdo(), $registry, StaticKeys::single(), $clock, readCacheTtlSeconds: CoreVerificationService::MAX_READ_CACHE_TTL_SECONDS + 1),
            'reservation 0' => static fn() => VerificationFactory::fromPdo(self::pdo(), $registry, StaticKeys::single(), $clock, consumeReservationSeconds: 0),
        ];

        foreach ($cases as $name => $build) {
            $thrown = null;

            try {
                $build();
            } catch (InvalidValueException $e) {
                $thrown = $e;
            }

            self::assertNotNull($thrown, $name);
        }

        $this->expectException(InvalidValueException::class);
        VerificationFactory::purgeFromPdo(self::pdo(), $registry, $clock, batchSize: 0);
    }
}
