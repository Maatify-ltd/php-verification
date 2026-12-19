<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The dependency boundary of gate G7 (Composer Package Standard §15): the shipped sources use exactly what
 * `composer.json` declares as a runtime requirement, every declared requirement is really used, and no optional
 * infrastructure (Redis) is a requirement or imported by the package.
 */
final class DependencyBoundaryTest extends TestCase
{
    /** Package => the namespace root its code is imported from. */
    private const array NAMESPACES = [
        'maatify/exceptions' => 'Maatify\\Exceptions\\',
        'maatify/php-persistence' => 'Maatify\\PhpPersistence\\',
        'maatify/shared-common' => 'Maatify\\SharedCommon\\',
        'psr/log' => 'Psr\\Log\\',
    ];

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> $manifest */
        $manifest = is_array($decoded) ? $decoded : [];

        return $manifest;
    }

    /** @return list<string> Every namespace imported by `use` or written fully qualified in the shipped sources. */
    private static function imported(): array
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all('/^use\s+(?:function\s+|const\s+)?([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)/m', (string) file_get_contents($file->getPathname()), $matches);
            array_push($found, ...$matches[1]);
        }

        return array_values(array_unique($found));
    }

    public function testEveryRequiredPackageIsUsedAndEveryImportedPackageIsRequired(): void
    {
        $require = self::manifest()['require'] ?? [];
        self::assertIsArray($require);
        $imports = self::imported();

        foreach (self::NAMESPACES as $package => $namespace) {
            self::assertArrayHasKey($package, $require, $package . ' is used by the runtime, so it must be a direct requirement.');
            self::assertNotSame([], array_filter($imports, static fn(string $name): bool => str_starts_with($name, $namespace)), $package . ' is required but nothing imports it.');
        }

        foreach ($imports as $name) {
            if (str_starts_with($name, 'Maatify\\Verification\\')) {
                continue;
            }

            $owned = array_filter(self::NAMESPACES, static fn(string $namespace): bool => str_starts_with($name, $namespace));
            $isPhp = !str_contains($name, '\\') || in_array(strstr($name, '\\', true), ['DateTimeImmutable', 'Closure'], true);
            self::assertTrue($owned !== [] || $isPhp, 'Imported from an undeclared package: ' . $name);
        }
    }

    public function testRequireContainsOnlyDirectRuntimeContractsAndNoOptionalInfrastructure(): void
    {
        $require = self::manifest()['require'] ?? [];
        self::assertIsArray($require);
        $expected = ['php', 'ext-pdo', 'ext-pdo_mysql', ...array_keys(self::NAMESPACES)];
        $actual = array_keys($require);
        sort($expected);
        sort($actual);

        self::assertSame($expected, $actual, 'The runtime requirements are exactly the contracts the sources use.');

        foreach ($actual as $name) {
            self::assertDoesNotMatchRegularExpression('~redis|predis~i', (string) $name, 'Redis is an optional adapter, never a requirement of the package.');
        }
    }

    public function testNoShippedSourceImportsRedisOrAClientLibrary(): void
    {
        foreach (self::imported() as $name) {
            self::assertDoesNotMatchRegularExpression('~^\\\\?(Redis|Predis)\b~', $name, $name);
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                self::assertDoesNotMatchRegularExpression('~new\s+\\\\?(Redis|Predis\\\\)|extension_loaded\(\s*[\'"]redis~i', (string) file_get_contents($file->getPathname()), $file->getFilename());
            }
        }
    }
}
