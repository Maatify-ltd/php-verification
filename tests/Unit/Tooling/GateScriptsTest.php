<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Each verification gate must fail in the very case it exists to catch. A gate that passes on a defective tree is
 * worse than no gate, so every script is run against a throwaway tree that is defective in exactly one way, next to
 * a clean tree that proves the same script can pass.
 */
final class GateScriptsTest extends TestCase
{
    /** @var list<string> */
    private array $trees = [];

    protected function tearDown(): void
    {
        foreach ($this->trees as $tree) {
            self::remove($tree);
        }
    }

    private static function remove(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }

        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0o755);

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }

                if ($item->isDir() && !$item->isLink()) {
                    @chmod($item->getPathname(), 0o755);
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }

            rmdir($path);

            return;
        }

        unlink($path);
    }

    /** A package-shaped tree holding the named script and clean PHP files in every linted path. */
    private function tree(string $script): string
    {
        $tree = sys_get_temp_dir() . '/gate-' . bin2hex(random_bytes(6));
        mkdir($tree . '/scripts', 0o755, true);

        foreach (['src', 'tests', 'examples'] as $directory) {
            mkdir($tree . '/' . $directory);
            file_put_contents($tree . '/' . $directory . '/Ok.php', "<?php\n\nreturn 1;\n");
        }

        file_put_contents($tree . '/.php-cs-fixer.php', "<?php\n\nreturn [];\n");
        file_put_contents($tree . '/scripts/Tool.php', "<?php\n\nreturn 1;\n");
        copy(dirname(__DIR__, 3) . '/scripts/' . $script, $tree . '/scripts/' . $script);
        chmod($tree . '/scripts/' . $script, 0o755);
        $this->trees[] = $tree;

        return $tree;
    }

    /** @return array{int, string} Exit status and the combined output. */
    private static function execute(string $tree, string $script): array
    {
        $output = [];
        exec('cd ' . escapeshellarg($tree) . ' && bash scripts/' . $script . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function testLintPassesACleanTree(): void
    {
        self::assertSame(0, self::execute($this->tree('lint-php.sh'), 'lint-php.sh')[0]);
    }

    public function testLintFailsWhenARequiredPathIsMissing(): void
    {
        $tree = $this->tree('lint-php.sh');
        self::remove($tree . '/examples');

        [$status, $output] = self::execute($tree, 'lint-php.sh');

        self::assertSame(1, $status, 'A deleted examples/ directory must not pass: ' . $output);
        self::assertStringContainsString('examples', $output);
    }

    public function testLintFailsOnASyntaxErrorInAnyLintedPath(): void
    {
        foreach (['src', 'tests', 'examples', 'scripts'] as $directory) {
            $tree = $this->tree('lint-php.sh');
            file_put_contents($tree . '/' . $directory . '/Broken.php', "<?php\n\nreturn (;\n");

            self::assertSame(1, self::execute($tree, 'lint-php.sh')[0], $directory . '/ is linted');
        }
    }

    public function testLintCoversTheGovernanceHelperWhenItExists(): void
    {
        $tree = $this->tree('lint-php.sh');
        mkdir($tree . '/.agents/helpers', 0o755, true);
        file_put_contents($tree . '/.agents/helpers/maatify-governance-context.php', "<?php\n\nreturn (;\n");

        self::assertSame(1, self::execute($tree, 'lint-php.sh')[0]);
    }

    public function testLintFailsWhenFindCannotReadADirectory(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not bind the superuser.');
        }

        $tree = $this->tree('lint-php.sh');
        mkdir($tree . '/src/Hidden');
        file_put_contents($tree . '/src/Hidden/A.php', "<?php\n\nreturn 1;\n");
        chmod($tree . '/src/Hidden', 0o000);

        try {
            $status = self::execute($tree, 'lint-php.sh')[0];
        } finally {
            chmod($tree . '/src/Hidden', 0o755);
        }

        self::assertNotSame(0, $status, 'A find failure must fail the gate, not be swallowed.');
    }

    public function testWhitespaceGatePassesACleanTreeAndFailsOnTrailingSpaceAndCarriageReturns(): void
    {
        $clean = $this->tree('check-whitespace.sh');
        self::assertSame(0, self::execute($clean, 'check-whitespace.sh')[0]);

        $trailing = $this->tree('check-whitespace.sh');
        file_put_contents($trailing . '/src/Ok.php', "<?php\n\nreturn 1; \n");
        self::assertSame(1, self::execute($trailing, 'check-whitespace.sh')[0]);

        $crlf = $this->tree('check-whitespace.sh');
        file_put_contents($crlf . '/src/Ok.php', "<?php\r\n\r\nreturn 1;\r\n");
        [$status, $output] = self::execute($crlf, 'check-whitespace.sh');
        self::assertSame(1, $status, 'A CRLF file must not pass: ' . $output);
        self::assertStringContainsString('Carriage return', $output);
    }

    public function testWhitespaceGateAlsoCatchesCarriageReturnsInTrackedFilesOfAGitTree(): void
    {
        $tree = $this->tree('check-whitespace.sh');
        file_put_contents($tree . '/src/Ok.php', "<?php\r\n\r\nreturn 1;\r\n");
        exec('cd ' . escapeshellarg($tree) . ' && git init -q && git add -A 2>&1', $ignored, $initStatus);
        self::assertSame(0, $initStatus);

        self::assertSame(1, self::execute($tree, 'check-whitespace.sh')[0]);
    }

    public function testTheConsumerHarnessSwallowsNoFailureAndBuildsItsArtifactThroughTheTestedBuilder(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/verify-consumer.sh');

        self::assertStringNotContainsString('|| true', $script, 'A harness step that cannot fail proves nothing.');
        self::assertStringContainsString('build-artifact-tree.sh', $script, 'The artifact comes from the builder that ArtifactTreeTest proves against git archive.');
    }

    public function testStrictPsrAutoloadingIsPartOfTheStaticGate(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $scripts = $manifest['scripts'] ?? null;
        self::assertIsArray($scripts);

        self::assertSame('@composer dump-autoload --optimize --strict-psr', $scripts['check:autoload'] ?? null);
        $static = $scripts['check:static'] ?? [];
        self::assertIsArray($static);
        self::assertContains('@check:autoload', $static);
    }

    public function testStrictPsrRejectsAClassThatDoesNotMatchItsPath(): void
    {
        $tree = sys_get_temp_dir() . '/psr-' . bin2hex(random_bytes(6));
        $this->trees[] = $tree;
        mkdir($tree . '/src', 0o755, true);
        file_put_contents($tree . '/composer.json', '{"autoload":{"psr-4":{"Demo\\\\":"src/"}},"config":{"lock":false}}');
        file_put_contents($tree . '/src/Right.php', "<?php\n\nnamespace Demo;\n\nfinal class Right {}\n");

        exec('cd ' . escapeshellarg($tree) . ' && composer dump-autoload --optimize --strict-psr 2>&1', $clean, $cleanStatus);
        self::assertSame(0, $cleanStatus, implode("\n", $clean));

        file_put_contents($tree . '/src/Wrong.php', "<?php\n\nnamespace Demo;\n\nfinal class NotWrong {}\n");
        exec('cd ' . escapeshellarg($tree) . ' && composer dump-autoload --optimize --strict-psr 2>&1', $broken, $brokenStatus);
        self::assertNotSame(0, $brokenStatus, 'A class outside its PSR-4 path must fail the strict check.');
    }
}
