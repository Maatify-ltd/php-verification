<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Redis;

use PHPUnit\Framework\TestCase;

/**
 * B2-04: the Redis layer is optional, so asking for a bridge whose prerequisite is not installed is reported with a
 * semantic exception (`CapabilityUnavailableException`), not with the language's `TypeError` about a missing class.
 * Each case runs in a clean process whose autoloader knows only this package and its own dependency, so the client
 * library is genuinely absent from it.
 */
final class CapabilityUnavailableTest extends TestCase
{
    /** Builds `$class` in a process without the client library and prints the exception class that came out. */
    private static function outcomeOf(string $class, bool $withoutExtensions): string
    {
        $root = dirname(__DIR__, 3);
        $script = <<<'PHP'
            spl_autoload_register(static function (string $class) use ($argv): void {
                foreach (['Maatify\\Verification\\' => '/src/', 'Maatify\\Exceptions\\' => '/vendor/maatify/exceptions/src/'] as $prefix => $directory) {
                    if (str_starts_with($class, $prefix)) {
                        $file = $argv[1] . $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                        if (is_file($file)) {
                            require $file;
                        }
                    }
                }
            });
            try {
                new ($argv[2])(new stdClass());
                echo 'constructed';
            } catch (Throwable $exception) {
                echo $exception::class;
            }
            PHP;
        $command = escapeshellarg(PHP_BINARY) . ($withoutExtensions ? ' -n' : '') . ' -r ' . escapeshellarg($script) . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($class) . ' 2>&1';
        $output = [];
        exec($command, $output);

        return trim(implode("\n", $output));
    }

    public function testThePhpRedisBridgeWithoutTheExtensionReportsTheCapability(): void
    {
        self::assertSame(
            'Maatify\Verification\Exception\CapabilityUnavailableException',
            self::outcomeOf('Maatify\Verification\Adapter\Redis\Client\PhpRedisScriptClient', true),
        );
    }

    public function testThePredisBridgeWithoutTheLibraryReportsTheCapability(): void
    {
        self::assertSame(
            'Maatify\Verification\Exception\CapabilityUnavailableException',
            self::outcomeOf('Maatify\Verification\Adapter\Redis\Client\PredisScriptClient', false),
        );
    }
}
