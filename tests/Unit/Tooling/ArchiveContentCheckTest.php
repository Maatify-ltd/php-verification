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

        return $tree;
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

    public function testAMissingTreeIsAUsageError(): void
    {
        self::assertSame(64, self::check(sys_get_temp_dir() . '/does-not-exist-' . bin2hex(random_bytes(4)))[0]);
    }
}
