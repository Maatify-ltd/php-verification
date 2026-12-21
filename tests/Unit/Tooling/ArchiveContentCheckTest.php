<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;

/** The archive content gate must pass a consumer-shaped tree and fail on each defect it exists to catch. */
final class ArchiveContentCheckTest extends TestCase
{
    private const array REQUIRED = [
        'composer.json', 'LICENSE', 'README.md', 'CHANGELOG.md', 'SECURITY.md',
        'VERIFICATION_PACKAGE_REFERENCE.md', 'llms.txt', 'docs/guides/USAGE_GUIDE.md',
    ];

    /** @var list<string> */
    private array $trees = [];

    protected function tearDown(): void
    {
        foreach ($this->trees as $tree) {
            exec('rm -rf ' . escapeshellarg($tree));
        }
    }

    private function tree(): string
    {
        $tree = sys_get_temp_dir() . '/archive-content-' . bin2hex(random_bytes(6));
        $this->trees[] = $tree;

        foreach (self::REQUIRED as $file) {
            self::put($tree . '/' . $file);
        }

        foreach (['src', 'schema', 'examples'] as $directory) {
            self::put($tree . '/' . $directory . '/keep.txt');
        }

        self::put($tree . '/scripts/run.sh');
        self::manifest($tree, ['verify' => 'scripts/run.sh']);

        return $tree;
    }

    /** @param array<string, string|list<string>> $scripts */
    private static function manifest(string $tree, array $scripts): void
    {
        file_put_contents($tree . '/composer.json', json_encode(['scripts' => $scripts], JSON_THROW_ON_ERROR));
    }

    private static function put(string $path): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        file_put_contents($path, "x\n");
    }

    /** @return array{int, string} */
    private static function check(string $tree): array
    {
        $output = [];
        exec('php ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/check-archive-content.php') . ' ' . escapeshellarg($tree) . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function testAConsumerShapedTreePasses(): void
    {
        self::assertSame(0, self::check($this->tree())[0]);
    }

    public function testEveryRequiredFileIsRequired(): void
    {
        foreach ([...self::REQUIRED, 'src', 'schema', 'examples'] as $path) {
            $tree = $this->tree();
            exec('rm -rf ' . escapeshellarg($tree . '/' . $path));

            [$status, $output] = self::check($tree);

            self::assertSame(1, $status, 'Removing ' . $path . ' must fail: ' . $output);
            self::assertStringContainsString('missing required: ' . $path, $output);
        }
    }

    public function testEveryDevelopmentAssetIsRefused(): void
    {
        $prohibited = [
            'AGENTS.md' => 'AGENTS.md',
            '.agents/skill.md' => '.agents',
            '.claude/settings.json' => '.claude',
            '.github/workflows/ci.yml' => '.github',
            'docs/php-engineering-standards/STANDARDS_MANIFEST.md' => 'docs/php-engineering-standards',
            'docs/decisions/DECISIONS_INDEX.md' => 'docs/decisions',
            'docs/design.md' => 'docs/design.md',
            'docs/build-plan.md' => 'docs/build-plan.md',
            'docs/verification/php-8.6-security.json' => 'docs/verification',
            'docs/verification-package-evidence/README.md' => 'docs/verification-package-evidence',
            'composer.lock' => 'composer.lock',
            'vendor/autoload.php' => 'vendor',
            '.env' => '.env',
        ];

        foreach ($prohibited as $path => $entry) {
            $tree = $this->tree();
            self::put($tree . '/' . $path);

            [$status, $output] = self::check($tree);

            self::assertSame(1, $status, 'Shipping ' . $path . ' must fail: ' . $output);
            self::assertStringContainsString('prohibited present: ' . $entry . "\n", $output . "\n");
        }
    }

    public function testAComposerScriptThatRunsAFileTheArchiveDoesNotShipIsRefused(): void
    {
        $tree = $this->tree();
        self::manifest($tree, ['verify' => '@php scripts/gone.php --flag', 'check' => ['scripts/run.sh', 'scripts/also-gone.sh']]);

        [$status, $output] = self::check($tree);

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('does not ship: scripts/gone.php', $output);
        self::assertStringContainsString('does not ship: scripts/also-gone.sh', $output);
    }

    public function testAComposerScriptThatReadsAnExcludedAssetIsRefused(): void
    {
        $tree = $this->tree();
        self::manifest($tree, ['lint' => 'scripts/run.sh .github/workflows']);

        [$status, $output] = self::check($tree);

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('composer script reads an excluded asset: .github', $output);
    }

    public function testAShippedScriptThatReadsAnExcludedAssetIsRefused(): void
    {
        foreach (['docs/php-engineering-standards', 'docs/decisions', 'docs/verification', 'docs/design.md', 'docs/build-plan.md', '.github'] as $asset) {
            $tree = $this->tree();
            file_put_contents($tree . '/scripts/lib.php', "<?php\nreturn \$root . '/" . $asset . "/x';\n");

            [$status, $output] = self::check($tree);

            self::assertSame(1, $status, $asset . ': ' . $output);
            self::assertStringContainsString('shipped script reads an excluded asset: ' . $asset . ' in scripts/lib.php', $output);
        }
    }

    public function testAnUnreadableManifestIsRefused(): void
    {
        $tree = $this->tree();
        file_put_contents($tree . '/composer.json', 'not json');

        [$status, $output] = self::check($tree);

        self::assertSame(1, $status);
        self::assertStringContainsString('composer.json is not valid JSON', $output);
    }

    public function testAMissingTreeIsAUsageError(): void
    {
        self::assertSame(64, self::check(sys_get_temp_dir() . '/does-not-exist-' . bin2hex(random_bytes(4)))[0]);
    }
}
