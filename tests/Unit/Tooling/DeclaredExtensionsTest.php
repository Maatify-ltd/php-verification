<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionFunction;
use SplFileInfo;

/**
 * Every PHP extension whose functions the shipped sources call is either part of PHP itself (it cannot be
 * disabled) or a declared `ext-*` requirement. Without the declaration, an install on a PHP built without the
 * extension passes `composer install` and fails at run time on the mandatory ledger path.
 *
 * The scan resolves each called function to its extension by reflection, so it needs no list of function names.
 */
final class DeclaredExtensionsTest extends TestCase
{
    /** Extensions that PHP 8.4+ always ships and that cannot be disabled at build time. */
    private const array ALWAYS_AVAILABLE = ['Core', 'standard', 'date', 'hash', 'json', 'pcre', 'random', 'spl', 'reflection'];

    /** @return array<string, list<string>> Extension name => the shipped files calling one of its functions. */
    private static function calledExtensions(): array
    {
        $found = [];
        $root = dirname(__DIR__, 3) . '/src';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (self::calledFunctions((string) file_get_contents($file->getPathname())) as $function) {
                $extension = (new ReflectionFunction($function))->getExtension();

                if ($extension !== null) {
                    $found[strtolower($extension->getName())][] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        return array_map(static fn(array $files): array => array_values(array_unique($files)), $found);
    }

    /**
     * @param string $code
     * @return list<non-empty-string> Names of global functions called in the code.
     */
    private static function calledFunctions(string $code): array
    {
        $tokens = array_values(PhpToken::tokenize($code));
        $calls = [];

        foreach ($tokens as $index => $token) {
            if ($token->id !== T_STRING || !function_exists($token->text)) {
                continue;
            }

            $next = self::neighbour($tokens, $index, 1);
            $previous = self::neighbour($tokens, $index, -1);

            if ($next?->text !== '(') {
                continue;
            }

            if ($previous !== null && in_array($previous->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }

            $calls[] = $token->text;
        }

        return array_values(array_unique($calls));
    }

    /** @param list<PhpToken> $tokens */
    private static function neighbour(array $tokens, int $index, int $step): ?PhpToken
    {
        for ($i = $index + $step; isset($tokens[$i]); $i += $step) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i];
            }
        }

        return null;
    }

    public function testEveryOptionalExtensionTheSourcesCallIsADeclaredRequirement(): void
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $require = $decoded['require'] ?? [];
        self::assertIsArray($require);

        foreach (self::calledExtensions() as $extension => $files) {
            if (in_array($extension, array_map('strtolower', self::ALWAYS_AVAILABLE), true)) {
                continue;
            }

            self::assertArrayHasKey('ext-' . $extension, $require, 'ext-' . $extension . ' is called from ' . implode(', ', $files) . ' but is not a declared requirement.');
        }
    }

    public function testTheScanSeesTheExtensionCallsItMustAndSkipsMethodsAndDeclarations(): void
    {
        self::assertSame(['ctype_digit'], self::calledFunctions('<?php return ctype_digit($x);'));
        self::assertSame([], self::calledFunctions('<?php $a->ctype_digit($x); A::ctype_digit($x); function ctype_digit() {}'));
    }
}
