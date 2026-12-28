<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The dependency boundary of gate G7 (Composer Package Standard §15): the shipped sources use exactly what
 * `composer.json` declares as a runtime requirement, every declared requirement is really used, and no optional
 * infrastructure (Redis) is a requirement of the package. The optional Redis layer (design 3.2) may name a client
 * library in exactly its two bridge files, each only for its own client; nothing else names a client, and the
 * core never points at the layer.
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

    /** The only files allowed to name a Redis client library, and the pattern of the one library each may name. */
    private const array BRIDGES = [
        'Adapter/Redis/Client/PhpRedisScriptClient.php' => '~(?<![\w\\\\])\\\\Redis\b~',
        'Adapter/Redis/Client/PredisScriptClient.php' => '~\bPredis\\\\~',
    ];

    /** A client import by `use`, or a client built by `new`, which no shipped file may contain outside its bridge. */
    private const string CLIENT_IMPORT = '~^use\s+(?:function\s+|const\s+)?\\\\?(Redis|Predis)\b~m';
    private const string CLIENT_CONSTRUCTION = '~new\s+\\\\?(Redis\b|Predis\\\\)~i';

    /** Where the optional layer lives: its path under `src/` and its namespace. */
    private const string LAYER_PATH = 'Adapter/Redis/';
    private const string LAYER_NAMESPACE = 'Maatify\\Verification\\Adapter\\Redis\\';

    /** The one probe of the optional extension: only the phpredis bridge may ask whether it is loaded (B2-04). */
    private const string EXTENSION_PROBE = '~extension_loaded\(\s*[\'"]redis~i';

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> $manifest */
        $manifest = is_array($decoded) ? $decoded : [];

        return $manifest;
    }

    /** @return list<SplFileInfo> Every shipped PHP file. */
    private static function sources(): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file;
            }
        }

        return $files;
    }

    private static function relative(SplFileInfo $file): string
    {
        return substr($file->getPathname(), strlen(dirname(__DIR__, 3) . '/src/'));
    }

    private static function isBridge(SplFileInfo $file): bool
    {
        return array_key_exists(self::relative($file), self::BRIDGES);
    }

    /** @return list<string> Every namespace imported by `use` in the shipped sources, the two bridge files excluded. */
    private static function imported(): array
    {
        $found = [];

        foreach (self::sources() as $file) {
            if (self::isBridge($file)) {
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
        $manifest = self::manifest();
        $require = $manifest['require'] ?? [];
        self::assertIsArray($require);
        $expected = ['php', 'ext-ctype', 'ext-pdo', 'ext-pdo_mysql', ...array_keys(self::NAMESPACES)];
        $actual = array_keys($require);
        sort($expected);
        sort($actual);

        self::assertSame($expected, $actual, 'The runtime requirements are exactly the contracts the sources use.');

        foreach ($actual as $name) {
            self::assertDoesNotMatchRegularExpression('~redis|predis~i', (string) $name, 'Redis is an optional adapter, never a requirement of the package.');
        }

        $suggest = $manifest['suggest'] ?? [];
        self::assertIsArray($suggest);
        self::assertArrayHasKey('ext-redis', $suggest, 'Both clients are suggested, never required.');
        self::assertArrayHasKey('predis/predis', $suggest);
    }

    public function testNoShippedSourceOutsideTheBridgesImportsOrBuildsARedisClient(): void
    {
        foreach (self::sources() as $file) {
            if (self::isBridge($file)) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            self::assertSame(0, preg_match(self::CLIENT_IMPORT, $code), self::relative($file) . ' imports a Redis client.');
            self::assertSame(0, preg_match(self::CLIENT_CONSTRUCTION, $code), self::relative($file) . ' builds a Redis client.');
            self::assertSame(0, preg_match(self::EXTENSION_PROBE, $code), self::relative($file) . ' probes for ext-redis outside its bridge.');
        }
    }

    public function testEachBridgeNamesOnlyItsOwnClientAndNeverBuildsOne(): void
    {
        $patterns = array_values(self::BRIDGES);

        foreach (array_keys(self::BRIDGES) as $index => $file) {
            $code = (string) file_get_contents(dirname(__DIR__, 3) . '/src/' . $file);
            $other = $patterns[1 - $index];

            self::assertSame(1, preg_match($patterns[$index], $code), $file . ' names its own client.');
            self::assertSame(0, preg_match($other, $code), $file . ' must not name the other client.');
            self::assertSame(0, preg_match(self::CLIENT_CONSTRUCTION, $code), $file . ' never builds a client: the consumer owns it.');
            self::assertSame($index === 0 ? 1 : 0, preg_match(self::EXTENSION_PROBE, $code), $file . ($index === 0 ? ' probes for its own extension.' : ' has no extension to probe.'));
        }
    }

    public function testTheCoreNeverPointsAtTheRedisLayer(): void
    {
        $layer = 0;

        foreach (self::sources() as $file) {
            $code = (string) file_get_contents($file->getPathname());

            if (str_starts_with(self::relative($file), self::LAYER_PATH)) {
                ++$layer;
                self::assertMatchesRegularExpression('~^namespace ' . preg_quote(rtrim(self::LAYER_NAMESPACE, '\\'), '~') . '\b~m', $code, self::relative($file) . ' is in the namespace the scan looks for.');

                continue;
            }

            self::assertStringNotContainsString(self::LAYER_NAMESPACE, $code, self::relative($file) . ': the dependency runs from the layer to the core only.');
        }

        self::assertGreaterThan(0, $layer, 'The layer must be where the scan expects it, or the scan checks nothing.');
    }

    public function testTheScansCatchWhatTheyMustAndAllowWhatTheyShould(): void
    {
        self::assertSame(1, preg_match(self::CLIENT_IMPORT, "use Redis;\n"));
        self::assertSame(1, preg_match(self::CLIENT_IMPORT, "use Predis\\Client;\n"));
        self::assertSame(1, preg_match(self::CLIENT_CONSTRUCTION, 'return new \\Redis();'));
        self::assertSame(1, preg_match(self::CLIENT_CONSTRUCTION, 'return new Predis\\Client();'));
        self::assertSame(1, preg_match(self::EXTENSION_PROBE, "if (!extension_loaded('redis')) {"));
        self::assertSame(0, preg_match(self::CLIENT_CONSTRUCTION, "if (!extension_loaded('redis')) {"));
        self::assertSame(0, preg_match(self::CLIENT_IMPORT, "use Maatify\\Verification\\Adapter\\Redis\\RedisReadCache;\n"));
        self::assertSame(1, preg_match(self::BRIDGES['Adapter/Redis/Client/PhpRedisScriptClient.php'], 'private \\Redis $redis'));
        self::assertSame(0, preg_match(self::BRIDGES['Adapter/Redis/Client/PhpRedisScriptClient.php'], 'use Maatify\\Verification\\Adapter\\Redis\\ScriptClientInterface;'));
    }
}
