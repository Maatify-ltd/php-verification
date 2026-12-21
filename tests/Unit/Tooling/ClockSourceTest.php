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

    /** A script reading the Redis server's clock, in any quoting, spacing or case (`call` or `pcall`). */
    private const string SERVER_CLOCK = '~redis\s*\.\s*p?call\s*\(\s*([\'"])\s*time\s*\1~i';

    /**
     * The one sanctioned second clock (design 3.2 ز): the issuance throttle's CONSUME script reads the Redis
     * server's `TIME`, so its window is judged by one clock inside one atomic script. The allowance is exact: one
     * occurrence, in `RedisIssuanceThrottle.php`, inside its CONSUME script, and nowhere else in `src/`.
     */
    public function testExactlyOneServerClockReadExistsAndItIsTheThrottleScript(): void
    {
        self::assertSame(['Adapter/Redis/RedisIssuanceThrottle.php' => 1], self::serverClockReads(dirname(__DIR__, 3) . '/src'));

        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Adapter/Redis/RedisIssuanceThrottle.php');
        self::assertSame(1, preg_match("~private const string CONSUME = <<<'LUA'(.*?)LUA;~s", $source, $script));
        self::assertSame(1, preg_match(self::SERVER_CLOCK, $script[1] ?? ''), 'The one read is inside the CONSUME script.');
    }

    /** The same scan finds a second read in another file, a second read in the same file, and a quoting variant. */
    public function testTheScanReportsAnyReadOutsideTheSanctionedOne(): void
    {
        $dir = sys_get_temp_dir() . '/clock-scan-' . bin2hex(random_bytes(4));
        mkdir($dir . '/Adapter/Redis', 0777, true);
        file_put_contents($dir . '/Adapter/Redis/RedisIssuanceThrottle.php', "<?php // redis.call('TIME')\n");

        try {
            self::assertSame(['Adapter/Redis/RedisIssuanceThrottle.php' => 1], self::serverClockReads($dir));

            file_put_contents($dir . '/Adapter/Redis/RedisReadCache.php', "<?php // redis.call(\"TIME\")\n");
            self::assertSame(['Adapter/Redis/RedisIssuanceThrottle.php' => 1, 'Adapter/Redis/RedisReadCache.php' => 1], self::serverClockReads($dir), 'Another file, double quotes.');

            file_put_contents($dir . '/Adapter/Redis/RedisIssuanceThrottle.php', "<?php // redis.call('TIME') redis.pcall( 'time' )\n");
            self::assertSame(2, self::serverClockReads($dir)['Adapter/Redis/RedisIssuanceThrottle.php'], 'A second read in the same file.');
        } finally {
            array_map('unlink', glob($dir . '/Adapter/Redis/*') ?: []);
            rmdir($dir . '/Adapter/Redis');
            rmdir($dir . '/Adapter');
            rmdir($dir);
        }
    }

    public function testTheServerClockDetectorCatchesEveryWayOfReadingItAndNothingElse(): void
    {
        foreach ([
            "redis.call('TIME')",
            'redis.call("TIME")',
            "redis.call( 'time' )",
            "redis . call ('Time')",
            "redis.pcall('TIME')",
            "local t = redis.call(\n    'TIME'\n)",
            'redis.call("TIME", 1)',
        ] as $variant) {
            self::assertSame(1, preg_match(self::SERVER_CLOCK, $variant), $variant);
        }

        foreach ([
            "redis.call('GET', 'TIME')",
            "redis.call('TIMEOUT')",
            "redis.call('TTL', KEYS[1])",
            "-- time",
            "\$clock->now()",
        ] as $other) {
            self::assertSame(0, preg_match(self::SERVER_CLOCK, $other), $other);
        }
    }

    /** @return array<string, int> Relative path => number of reads of the server clock. */
    private static function serverClockReads(string $directory): array
    {
        $found = [];

        foreach (self::sourceFiles($directory) as $file) {
            $count = preg_match_all(self::SERVER_CLOCK, (string) file_get_contents($file));

            if ($count > 0) {
                $found[substr($file, strlen($directory) + 1)] = $count;
            }
        }

        return $found;
    }

    /** @return list<string> */
    private static function sourceFiles(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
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
