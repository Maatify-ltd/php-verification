<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The consumer harness installs the artifact tree, so the tree must be exactly what `git archive` ships: a tracked
 * file is shipped even when a .gitignore pattern also matches it, an export-ignore file never is, and an untracked
 * ignored file never is. Each rule is checked against a real throwaway Git repository.
 */
final class ArtifactTreeTest extends TestCase
{
    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            exec('rm -rf ' . escapeshellarg($directory));
        }
    }

    private function directory(string $prefix): string
    {
        $directory = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o755, true);
        $this->directories[] = $directory;

        return $directory;
    }

    private static function sh(string $directory, string $command): string
    {
        $output = [];
        exec('cd ' . escapeshellarg($directory) . ' && ' . $command . ' 2>&1', $output, $status);
        self::assertSame(0, $status, $command . ': ' . implode("\n", $output));

        return implode("\n", $output);
    }

    private function repository(): string
    {
        $root = $this->directory('artifact-repo');
        mkdir($root . '/src');
        mkdir($root . '/build');
        file_put_contents($root . '/src/A.php', "<?php\n\nreturn 'committed';\n");
        file_put_contents($root . '/build/kept.txt', "tracked although build/ is ignored\n");
        file_put_contents($root . '/drop-me.txt', "to be deleted\n");
        file_put_contents($root . '/secret.txt', "export-ignored\n");
        file_put_contents($root . '/.gitignore', "ignored.txt\nbuild/\n");
        file_put_contents($root . '/.gitattributes', "secret.txt export-ignore\n");
        self::sh($root, 'git init -q && git add -A && git add -f build/kept.txt');
        self::sh($root, 'git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false commit -q -m base');

        return $root;
    }

    private function build(string $root): string
    {
        $destination = $this->directory('artifact-out');
        self::sh($root, 'bash ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/build-artifact-tree.sh') . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($destination));

        return $destination;
    }

    /** @return list<string> */
    private static function files(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);

            if ($file->isFile()) {
                $files[] = substr($file->getPathname(), strlen($directory) + 1);
            }
        }

        sort($files);

        return $files;
    }

    public function testACleanCommittedTreeIsExactlyWhatGitArchiveShips(): void
    {
        $root = $this->repository();
        $reference = $this->directory('artifact-reference');
        self::sh($root, 'git archive HEAD | tar -xf - -C ' . escapeshellarg($reference));

        $built = self::files($this->build($root));

        self::assertSame(self::files($reference), $built);
        self::assertContains('build/kept.txt', $built, 'A tracked file matched by .gitignore is shipped by git archive.');
        self::assertNotContains('secret.txt', $built, 'An export-ignore file is never shipped.');
    }

    public function testUncommittedEditsNewFilesAndDeletionsAreReflectedAndIgnoredUntrackedFilesAreNot(): void
    {
        $root = $this->repository();
        file_put_contents($root . '/src/A.php', "<?php\n\nreturn 'edited';\n");
        file_put_contents($root . '/new.txt', "new\n");
        file_put_contents($root . '/ignored.txt', "untracked and ignored\n");
        unlink($root . '/drop-me.txt');

        $out = $this->build($root);
        $built = self::files($out);

        self::assertStringContainsString('edited', (string) file_get_contents($out . '/src/A.php'));
        self::assertContains('new.txt', $built);
        self::assertNotContains('drop-me.txt', $built);
        self::assertNotContains('ignored.txt', $built);
        self::assertContains('build/kept.txt', $built, 'The tracked file matched by .gitignore must survive edits elsewhere in the tree.');
        self::assertNotContains('secret.txt', $built);
    }

    public function testARepositoryWithNoCommitYetStillBuildsFromItsFiles(): void
    {
        $root = $this->directory('artifact-fresh');
        file_put_contents($root . '/a.txt', "a\n");
        file_put_contents($root . '/.gitignore', "skip.txt\n");
        file_put_contents($root . '/skip.txt', "skipped\n");
        self::sh($root, 'git init -q');

        $built = self::files($this->build($root));

        self::assertContains('a.txt', $built);
        self::assertNotContains('skip.txt', $built);
    }

    public function testATreeWithoutGitMetadataIsCopiedWithoutVendor(): void
    {
        $root = $this->directory('artifact-plain');
        mkdir($root . '/vendor');
        file_put_contents($root . '/vendor/x.php', "x\n");
        file_put_contents($root . '/a.txt', "a\n");

        $built = self::files($this->build($root));

        self::assertContains('a.txt', $built);
        self::assertNotContains('vendor/x.php', $built);
    }
}
