<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Redis;

use PHPUnit\Framework\TestCase;

/**
 * The layer is dormant (design 3.2 أ): loading every class of it must never ask the autoloader for a Redis client
 * library, so an application that installs none keeps working. Proven in a clean process with a recording autoloader
 * placed in front of Composer's, so an accidental `use`-time or signature-time dependency would show up as a request.
 */
final class LazyLoadingTest extends TestCase
{
    public function testLoadingTheLayerNeverRequestsAClientLibrary(): void
    {
        $root = dirname(__DIR__, 3);
        $script = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            $requested = [];
            spl_autoload_register(static function (string $class) use (&$requested): void {
                if (str_starts_with($class, 'Predis\\') || $class === 'Redis') {
                    $requested[] = $class;
                }
            }, true, true);
            $files = array_merge(glob($argv[1] . '/src/Adapter/Redis/*.php') ?: [], glob($argv[1] . '/src/Adapter/Redis/Client/*.php') ?: []);
            sort($files);
            foreach ($files as $file) {
                $short = substr($file, strlen($argv[1] . '/src/'), -4);
                $class = 'Maatify\\Verification\\' . str_replace('/', '\\', $short);
                if (!class_exists($class) && !interface_exists($class)) {
                    fwrite(STDERR, 'not loadable: ' . $class);
                    exit(3);
                }
            }
            echo json_encode(['classes' => count($files), 'requested' => $requested]);
            PHP;

        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' ' . escapeshellarg($root) . ' 2>&1', $output, $code);
        $result = json_decode(implode("\n", $output), true);

        self::assertSame(0, $code, implode("\n", $output));
        self::assertIsArray($result);
        self::assertGreaterThanOrEqual(5, $result['classes'], 'Every class of the layer was loaded.');
        self::assertSame([], $result['requested'], 'No client library was requested while loading the layer.');
    }
}
