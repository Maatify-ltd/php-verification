<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Structure;

use JsonSerializable;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The source layout is a contract (Package Building Standard §§4, 5, 9): `src/{Responsibility}/` under the
 * declared `Single Capability` topology, technology after responsibility, type suffixes, filename = type name, and
 * DTOs that are `final readonly` and `JsonSerializable`. This guard keeps the layout from drifting.
 */
final class SourceStructureTest extends TestCase
{
    private const array RESPONSIBILITIES = ['Adapter', 'Config', 'Contract', 'Criteria', 'DTO', 'Enum', 'Exception', 'Factory', 'Repository', 'Service', 'ValueObject'];

    /** The use-case split inside the single capability (Package Building Standard §5): responsibilities sit under it. */
    private const string MANAGEMENT = 'Management/';

    private const array TECHNOLOGY_ROOTS = ['Redis', 'Persistence', 'Cache', 'Throttle', 'Crypto', 'Engine', 'Testing', 'Value', 'Policy', 'Result', 'Pdo', 'Memory'];

    /** @return list<string> repo-relative paths under src/ */
    private static function files(): array
    {
        $root = dirname(__DIR__, 3) . '/src';
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $found[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($found);

        return $found;
    }

    /** The path from its responsibility folder on. */
    private static function fromResponsibility(string $path): string
    {
        return str_starts_with($path, self::MANAGEMENT) ? substr($path, strlen(self::MANAGEMENT)) : $path;
    }

    /** @return class-string */
    private static function classOf(string $path): string
    {
        /** @var class-string $class */
        $class = 'Maatify\\Verification\\' . str_replace('/', '\\', substr($path, 0, -4));

        return $class;
    }

    public function testEveryFileLivesUnderADeclaredResponsibilityNeverATechnologyRoot(): void
    {
        $files = self::files();
        self::assertNotSame([], $files);

        foreach ($files as $path) {
            $first = explode('/', self::fromResponsibility($path))[0];
            self::assertContains($first, self::RESPONSIBILITIES, "$path is not under a responsibility folder.");
            self::assertNotContains($first, self::TECHNOLOGY_ROOTS, "$path sits under a technology root.");
        }
    }

    public function testTechnologyFoldersAreOnlyInsideAdapterOrRepository(): void
    {
        foreach (self::files() as $path) {
            $parts = explode('/', self::fromResponsibility($path));
            array_pop($parts);

            foreach (array_slice($parts, 1) as $folder) {
                if (in_array($folder, ['Redis', 'Pdo', 'Memory'], true)) {
                    self::assertContains($parts[0], ['Adapter', 'Repository'], "$path puts a technology folder outside Adapter/Repository.");
                }
            }
        }
    }

    public function testTheFilenameIsTheTypeNameAndTheSuffixMatchesTheKind(): void
    {
        foreach (self::files() as $path) {
            $class = self::classOf($path);
            self::assertTrue(
                class_exists($class) || interface_exists($class) || enum_exists($class),
                "$path does not declare $class.",
            );

            $reflection = new ReflectionClass($class);
            $name = $reflection->getShortName();
            $folder = explode('/', self::fromResponsibility($path))[0];

            if ($reflection->isInterface() && !str_starts_with($path, 'Contract/Conformance/')) {
                self::assertStringEndsWith('Interface', $name, "$class is an interface.");
            }

            if ($reflection->isEnum()) {
                self::assertStringEndsWith('Enum', $name, "$class is an enum.");
                self::assertSame('Enum', $folder);
            }

            if ($folder === 'DTO' && !$reflection->isInterface()) {
                self::assertStringEndsWith('DTO', $name, "$class is in DTO/.");
                self::assertTrue($reflection->isFinal() && $reflection->isReadOnly(), "$class must be final readonly.");
                self::assertTrue($reflection->implementsInterface(JsonSerializable::class), "$class must be JsonSerializable.");
            }

            if ($folder === 'Exception' && !$reflection->isInterface()) {
                self::assertStringEndsWith('Exception', $name);
            }

            if ($folder === 'Exception' && $reflection->isInterface()) {
                self::assertStringEndsWith('Interface', $name);
            }
        }
    }

    public function testCollectionDtosAreIterableAndJsonSerializable(): void
    {
        $view = new ReflectionClass(\Maatify\Verification\DTO\FlowViewDTO::class);
        self::assertTrue($view->implementsInterface(\IteratorAggregate::class));
        self::assertTrue($view->implementsInterface(JsonSerializable::class));
    }

    public function testNoCurrentUsageStillReferencesAnOldNamespaceOrPath(): void
    {
        $root = dirname(__DIR__, 3);
        $stale = [
            'Maatify\\Verification\\Engine\\', 'Maatify\\Verification\\Persistence\\', 'Maatify\\Verification\\Redis\\',
            'Maatify\\Verification\\Result\\', 'Maatify\\Verification\\Value\\', 'Maatify\\Verification\\Policy\\',
            'Maatify\\Verification\\Cache\\', 'Maatify\\Verification\\Throttle\\', 'Maatify\\Verification\\Crypto\\',
            'Maatify\\Verification\\Testing\\', 'Maatify\\Verification\\VerificationServiceInterface',
        ];

        $targets = array_merge(
            self::phpIn($root . '/src'),
            self::phpIn($root . '/tests'),
            self::phpIn($root . '/examples'),
            [$root . '/README.md', $root . '/VERIFICATION_PACKAGE_REFERENCE.md', $root . '/llms.txt', $root . '/docs/guides/USAGE_GUIDE.md', $root . '/composer.json'],
        );

        foreach ($targets as $file) {
            if ($file === __FILE__ || !is_file($file)) {
                continue;
            }

            $content = (string) file_get_contents($file);

            foreach ($stale as $old) {
                self::assertStringNotContainsString($old, str_replace('\\\\', '\\', $content), basename($file) . " still references $old");
            }
        }
    }

    public function testCurrentDocumentationUsesTheCurrentTypeNamesAndPaths(): void
    {
        $root = dirname(__DIR__, 3);
        $docs = ['README.md', 'VERIFICATION_PACKAGE_REFERENCE.md', 'llms.txt', 'CONTRIBUTING.md', 'SECURITY.md', 'schema/README.md', 'docs/design.md', 'docs/build-plan.md', 'docs/guides/USAGE_GUIDE.md'];
        $names = '~(?<![\w\\\\])(FlowView|LiveFlow|ErasureReport|InvalidationReport|PurgeReport|StartOutcome|IssueOutcome|CacheInvalidationHandle|FlowState|ConsumeMode|CodeKind|ErasureStatus|IssueMode|ReadConsistency|TransactionOwnership|CooldownActive|VerificationSuccess|AlreadyActive)(?![\w])~';
        $paths = '~src/(Engine|Persistence|Redis|Result|Value|Policy|Cache|Throttle|Crypto|Testing)\b|Verification\\\\(Engine|Persistence|Redis|Result|Value|Policy|Cache|Throttle|Crypto|Testing)\\\\|(?<![\w/\\\\])(Redis|Testing|Persistence|Engine(?!\\\\(Eligibility|ClockSource)))\\\\~';

        // The archive ships only part of the documentation; every file that is present is checked.
        self::assertFileExists($root . '/README.md');

        foreach ($docs as $doc) {
            if (!is_file($root . '/' . $doc)) {
                continue;
            }

            $content = (string) file_get_contents($root . '/' . $doc);
            $m = [];
            preg_match($names, $content, $m);
            $hit = $m[0] ?? '';
            self::assertSame('', $hit, "$doc still uses the old name $hit.");
            $m = [];
            preg_match($paths, str_replace('\\\\', '\\', $content), $m);
            $hit = $m[0] ?? '';
            self::assertSame('', $hit, "$doc still uses the old path $hit.");
        }
    }

    /** @return list<string> */
    private static function phpIn(string $dir): array
    {
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }
}
