<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionEnumBackedCase;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use SplFileInfo;
use Throwable;
use UnitEnum;

/**
 * The Package Reference owns the public API inventory. These tests compare it with the code in both directions: a
 * type, member or property that is added, removed or given another signature fails them until the Reference says the
 * same.
 */
final class ReferenceMemberInventoryTest extends TestCase
{
    public function testTheMemberListIsExactlyThePublicMembersOfThePublicTypes(): void
    {
        self::assertSame(1, preg_match('/^### Members\n.*?^```text\n(.*?)^```$/ms', self::reference(), $block), 'The Reference has one member list.');
        $listed = [];
        $type = '';

        foreach (explode("\n", rtrim($block[1] ?? '', "\n")) as $line) {
            $line = (string) preg_replace('~\s{2,}//.*$~', '', $line);

            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, '    ')) {
                self::assertNotSame('', $type, 'A member line follows the line of its type: ' . $line);
                $listed[$type][] = trim($line);

                continue;
            }

            $type = $line;
            self::assertArrayNotHasKey($type, $listed, 'One entry per type: ' . $type);
            $listed[$type] = [];
        }

        $actual = [];

        foreach (self::publicTypes() as $name => $class) {
            $members = self::members($class);

            if ($members !== []) {
                $actual[$name] = $members;
            }
        }

        foreach ([&$listed, &$actual] as &$map) {
            ksort($map);

            foreach ($map as &$members) {
                sort($members);
            }

            unset($members);
        }

        unset($map);
        self::assertSame($actual, $listed);
    }

    public function testEveryPublicTypeIsNamedInTheInventory(): void
    {
        $reference = self::reference();
        self::assertSame(1, preg_match('/^## Public API inventory$.*?^### Members$/ms', $reference, $inventory));
        self::assertSame(1, preg_match('/^### Exceptions$.*?^### /ms', $reference, $exceptions));

        foreach (self::publicTypes() as $class) {
            $where = $class->implementsInterface(Throwable::class) ? $exceptions[0] ?? '' : $inventory[0] ?? '';

            self::assertMatchesRegularExpression(
                '/`(?:[A-Za-z]+\\\\)*' . $class->getShortName() . '`/',
                $where,
                $class->getName() . ' is public and the inventory does not name it.',
            );
        }
    }

    public function testEveryPublicPropertyHasARowThatNamesItsTypeAndIt(): void
    {
        preg_match_all('/^\| (`[^|]*) \| ([^|]*) \|/m', self::reference(), $rows, PREG_SET_ORDER);

        foreach (self::publicTypes() as $class) {
            if ($class->isEnum() || $class->implementsInterface(Throwable::class)) {
                continue;
            }

            foreach ($class->getProperties() as $property) {
                if (!$property->isPublic()) {
                    continue;
                }

                $name = $property->getName();
                $found = false;

                foreach ($rows as $row) {
                    // Entity rows name the type and then the field; policy rows name the setting in the first cell.
                    $found = $found || ($class->getShortName() === 'VerificationPolicy'
                        ? str_contains($row[1], "`$name`")
                        : str_contains($row[1], '`' . $class->getShortName() . '`') && str_contains($row[2], "`$name`"));
                }

                self::assertTrue($found, $class->getShortName() . '::$' . $name . ' has no row in the Reference.');
            }
        }
    }

    private static function reference(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/VERIFICATION_PACKAGE_REFERENCE.md');
    }

    /** @return array<string, ReflectionClass<object>> Every type of `src/` not marked `@internal`, by its short path. */
    private static function publicTypes(): array
    {
        $root = dirname(__DIR__, 3) . '/src';
        $types = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            $name = str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            $class = 'Maatify\\Verification\\' . $name;
            self::assertTrue(class_exists($class) || interface_exists($class), $class);
            $reflection = new ReflectionClass($class);

            if (!self::isInternal($reflection->getDocComment())) {
                $types[$name] = $reflection;
            }
        }

        ksort($types);

        return $types;
    }

    private static function isInternal(string|false $docComment): bool
    {
        return preg_match('/^\s*\*\s*@internal\b/m', (string) $docComment) === 1;
    }

    /**
     * The constants, cases and methods a type declares for its consumers. A method taken unchanged from a public
     * interface of the package is listed under that interface, and a constructor that takes an internal type is not a
     * consumer entry point: the factory builds that class.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<string>
     */
    private static function members(ReflectionClass $class): array
    {
        $members = [];

        foreach ($class->getReflectionConstants() as $constant) {
            if (!$constant->isPublic() || $constant->getDeclaringClass()->getName() !== $class->getName() || self::isInternal($constant->getDocComment())) {
                continue;
            }

            if ($constant->isEnumCase()) {
                /** @var class-string<\BackedEnum> $enum */
                $enum = $class->getName();
                $value = (new ReflectionEnumBackedCase($enum, $constant->getName()))->getBackingValue();
                $members[] = 'case ' . $constant->getName() . ' = ' . self::value($value);
            } else {
                $members[] = 'const ' . $constant->getName() . ' = ' . self::value($constant->getValue());
            }
        }

        $inherited = [];

        foreach ($class->getInterfaces() as $interface) {
            if (str_starts_with($interface->getName(), 'Maatify\\Verification\\') && !self::isInternal($interface->getDocComment())) {
                foreach ($interface->getMethods() as $method) {
                    $inherited[] = self::signature($method);
                }
            }
        }

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class->getName() || self::isInternal($method->getDocComment())) {
                continue;
            }

            if (str_starts_with($method->getName(), '__') && !$method->isConstructor()) {
                continue;
            }

            if ($class->isEnum() && in_array($method->getName(), ['cases', 'from', 'tryFrom'], true)) {
                continue;
            }

            if ($method->isConstructor() && self::takesAnInternalType($method)) {
                continue;
            }

            $signature = self::signature($method);

            if (!in_array($signature, $inherited, true)) {
                $members[] = $signature;
            }
        }

        return $members;
    }

    private static function takesAnInternalType(ReflectionMethod $method): bool
    {
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && str_starts_with($type->getName(), 'Maatify\\Verification\\')) {
                /** @var class-string $name */
                $name = $type->getName();

                if (self::isInternal((new ReflectionClass($name))->getDocComment())) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function signature(ReflectionMethod $method): string
    {
        $class = $method->getDeclaringClass()->getShortName();
        $parameters = array_map(
            static function (ReflectionParameter $parameter) use ($class): string {
                $text = self::type($parameter->getType(), $class) . ' ' . ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->getName();

                return $parameter->isDefaultValueAvailable() ? $text . ' = ' . self::value($parameter->getDefaultValue()) : $text;
            },
            $method->getParameters(),
        );
        $return = self::type($method->getReturnType(), $class);

        return ($method->isStatic() ? 'static ' : '') . $method->getName() . '(' . implode(', ', $parameters) . ')'
            . ($return === '' ? '' : ': ' . $return);
    }

    /** The type without its namespaces; `self` is written as the class, which PHP versions report differently. */
    private static function type(?ReflectionType $type, string $class): string
    {
        return (string) preg_replace(['/(?:[A-Za-z_]+\\\\)+/', '/\bself\b/'], ['', $class], (string) $type);
    }

    private static function value(mixed $value): string
    {
        if ($value instanceof UnitEnum) {
            return (new ReflectionClass($value))->getShortName() . '::' . $value->name;
        }

        if (is_object($value)) {
            return 'new ' . (new ReflectionClass($value))->getShortName() . '()';
        }

        if (is_array($value)) {
            $items = [];

            foreach ($value as $key => $item) {
                $items[] = (array_is_list($value) ? '' : self::value($key) . ' => ') . self::value($item);
            }

            return '[' . implode(', ', $items) . ']';
        }

        return $value === null ? 'null' : var_export($value, true);
    }
}
