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

            $relative = substr($file->getPathname(), strlen($root) + 1);

            foreach (self::calledFunctions((string) file_get_contents($file->getPathname())) as $function) {
                $extension = self::extensionOf($function, 'function_exists');

                if ($extension !== null) {
                    $found[$extension][] = $relative;
                }
            }
        }

        return array_map(static fn(array $files): array => array_values(array_unique($files)), $found);
    }

    /**
     * Functions that belong to an optional extension, by name prefix. Used only when the function is not callable in the
     * environment running the test (the extension is not loaded), so that a missing extension can never hide a call:
     * a called function that is neither resolvable by reflection nor covered here fails the scan instead of being skipped.
     */
    private const array OPTIONAL_PREFIXES = [
        'ctype_' => 'ctype', 'mb_' => 'mbstring', 'iconv' => 'iconv', 'bc' => 'bcmath', 'gmp_' => 'gmp',
        'curl_' => 'curl', 'sodium_' => 'sodium', 'openssl_' => 'openssl', 'gz' => 'zlib', 'simplexml_' => 'simplexml',
        'xml' => 'xml', 'dom_' => 'dom', 'igbinary_' => 'igbinary', 'msgpack_' => 'msgpack', 'apcu_' => 'apcu',
    ];

    /**
     * The extension (lower-case) a global function belongs to, or null for a genuine user function. A name the running
     * PHP does not resolve to an internal function is attributed by prefix; one that cannot be attributed at all fails,
     * so the scan is never silent.
     *
     * @param callable(string): bool $exists
     */
    private static function extensionOf(string $function, callable $exists): ?string
    {
        $resolvable = $exists($function);

        if ($resolvable) {
            $extension = (new ReflectionFunction($function))->getExtension();

            if ($extension !== null) {
                return strtolower($extension->getName());
            }
        }

        // Not an internal function here: either the extension is not loaded, or a userland polyfill (for example
        // symfony/polyfill-ctype) defines the name and would otherwise mask the missing extension.
        foreach (self::OPTIONAL_PREFIXES as $prefix => $extension) {
            if (str_starts_with($function, $prefix)) {
                return $extension;
            }
        }

        if ($resolvable) {
            return null;
        }

        self::fail('The function ' . $function . '() is called from src/ but cannot be attributed to any extension here: it is neither callable in this PHP nor covered by OPTIONAL_PREFIXES.');
    }

    /**
     * @param string $code
     * @return list<string> Names of global functions called in the code.
     */
    private static function calledFunctions(string $code): array
    {
        $tokens = array_values(PhpToken::tokenize($code));
        $calls = [];

        foreach ($tokens as $index => $token) {
            $isFullyQualified = $token->id === T_NAME_FULLY_QUALIFIED && substr_count($token->text, '\\') === 1;

            if ($token->id !== T_STRING && !$isFullyQualified) {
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

            $calls[] = ltrim($token->text, '\\');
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

    public function testACallToAFunctionOfAnUnavailableExtensionIsStillAttributed(): void
    {
        $never = static fn(string $name): bool => false;

        // Negative witness: with no function resolvable (extension not loaded), the old filter dropped these silently.
        self::assertSame('mbstring', self::extensionOf('mb_strlen', $never));
        self::assertSame('ctype', self::extensionOf('ctype_digit', $never));
        self::assertSame('gmp', self::extensionOf('gmp_add', $never));
        self::assertSame('core', self::extensionOf('strlen', 'function_exists'));
    }

    public function testAnUnattributableUnresolvableCallFailsInsteadOfBeingSkipped(): void
    {
        try {
            self::extensionOf('zzz_unknown_extension_call', static fn(string $name): bool => false);
        } catch (\Throwable $failure) {
            self::assertStringContainsString('zzz_unknown_extension_call', $failure->getMessage());

            return;
        }

        self::fail('An unattributable call must fail the scan.');
    }

    public function testAPolyfillDefinedNameDoesNotMaskItsExtension(): void
    {
        // Under dev dependencies the polyfill makes ctype_digit() callable even without ext-ctype.
        self::assertSame('ctype', self::extensionOf('ctype_digit', static fn(string $name): bool => true));
    }

    public function testAFullyQualifiedGlobalCallIsScanned(): void
    {
        self::assertSame(['ctype_digit'], self::calledFunctions('<?php return \\ctype_digit($x);'));
    }
}
