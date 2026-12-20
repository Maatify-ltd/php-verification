<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Support;

use LogicException;
use Maatify\Verification\Tests\Support\IniSetting;
use PHPUnit\Framework\TestCase;
use Throwable;

final class IniSettingTest extends TestCase
{
    private const string NAME = 'precision';

    public function testTheSettingChangesInsideTheBodyAndIsRestoredAfterIt(): void
    {
        $before = ini_get(self::NAME);

        $seen = IniSetting::during(self::NAME, '7', static fn() => ini_get(self::NAME));

        self::assertSame('7', $seen);
        self::assertSame($before, ini_get(self::NAME));
    }

    public function testTheSettingIsRestoredWhenThePreparationInsideTheBodyFails(): void
    {
        $before = ini_get(self::NAME);

        $failure = self::failureOf(static fn() => IniSetting::during(self::NAME, '7', static function (): never {
            throw new LogicException('preparation failed');
        }));

        self::assertSame('preparation failed', $failure?->getMessage(), 'The failure of the body must reach the caller.');
        self::assertSame($before, ini_get(self::NAME), 'A failing body must not leave the setting changed.');
    }

    private static function failureOf(callable $operation): ?Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }

    public function testTheValueOfTheBodyIsReturned(): void
    {
        self::assertSame(42, IniSetting::during(self::NAME, '7', static fn(): int => 42));
    }
}
