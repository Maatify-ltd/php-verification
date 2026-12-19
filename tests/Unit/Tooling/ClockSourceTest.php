<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The single time source (gate G7): every instant the library decides on comes from the injected
 * `ClockInterface`, never from the database server (`NOW()` and friends) or the PHP process clock. The scan reads
 * the shipped sources; the matching behavioral proof (an injected clock far from the real time) is
 * `Integration\Engine\ClockSourceTest`.
 */
final class ClockSourceTest extends TestCase
{
    /** SQL clock reads (not a method that happens to be called `now`), PHP clock functions, and clock-reading constructors. */
    private const string FORBIDDEN = '(?<![\w>:$])(?-i:CURRENT_TIMESTAMP|CURRENT_DATE|CURRENT_TIME|UTC_TIMESTAMP|LOCALTIMESTAMP|LOCALTIME)\b'
        . '|(?<![\w>:$])(?<!function )(now|curdate|curtime|sysdate|utc_timestamp|unix_timestamp|localtime|localtimestamp)\s*\('
        . '|(?<![\w:>$])(?<!function )(time|microtime|date|gmdate|strtotime|hrtime|mktime|gettimeofday)\s*\('
        . '|new\s+\\\\?DateTime(Immutable)?\s*\(\s*\)'
        . "|new\s+\\\\?DateTime(Immutable)?\s*\(\s*['\"](now|today|tomorrow|yesterday)['\"]"
        . '|DateTime(Immutable)?::createFromFormat\s*\(\s*[\'"]U';

    public function testNoShippedSourceReadsTheServerOrProcessClock(): void
    {
        $hits = self::scan(dirname(__DIR__, 3) . '/src');

        self::assertSame([], $hits, "Time must come from ClockInterface:\n" . implode("\n", $hits));
    }

    public function testTheScanCatchesEveryWayOfReadingTheClock(): void
    {
        foreach ([
            '$x = time();',
            '$x = date("Y");',
            "\$s = 'SELECT NOW()';",
            "\$s = 'WHERE a < CURRENT_TIMESTAMP';",
            "\$s = 'UNIX_TIMESTAMP()';",
            '$d = new DateTimeImmutable();',
            "\$d = new \\DateTimeImmutable('now');",
            '$t = microtime(true);',
            '$t = hrtime(true);',
            "local now = os.time()",
        ] as $line) {
            self::assertMatchesRegularExpression('~' . str_replace('~', '\~', self::FORBIDDEN) . '~i', $line, $line);
        }

        foreach ([
            '$d = new DateTimeImmutable($stored, $utc);',
            "\$d = \$clock->now();",
            "// runtime(s) and times",
            "\$s = 'created_at = :created_at';",
        ] as $line) {
            self::assertDoesNotMatchRegularExpression('~' . str_replace('~', '\~', self::FORBIDDEN) . '~i', $line, $line);
        }
    }

    /**
     * The one sanctioned second clock (design 3.2 ز): the throttle script reads the Redis server's `TIME`, so its
     * window is judged by one clock inside one atomic script. No other file of the layer may read it.
     */
    public function testOnlyTheThrottleScriptReadsTheRedisServerClock(): void
    {
        $files = [];

        foreach (glob(dirname(__DIR__, 3) . '/src/Redis/{,Client/}*.php', GLOB_BRACE) ?: [] as $file) {
            if (preg_match("~redis\.call\(\s*'TIME'~", (string) file_get_contents($file)) === 1) {
                $files[] = basename($file);
            }
        }

        self::assertSame(['RedisIssuanceThrottle.php'], $files);
    }

    /** @return list<string> */
    private static function scan(string $directory): array
    {
        $hits = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
                $code = preg_replace('~^\s*(\*|//|/\*).*$~', '', $line) ?? '';

                if ($code !== '' && preg_match('~' . str_replace('~', '\~', self::FORBIDDEN) . '~i', $code) === 1) {
                    $hits[] = substr($file->getPathname(), strlen($directory) + 1) . ':' . ($number + 1) . ': ' . trim($line);
                }
            }
        }

        return $hits;
    }
}
