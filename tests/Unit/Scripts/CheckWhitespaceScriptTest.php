<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Scripts;

use Maatify\Verification\Tests\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;

/**
 * scripts/check-whitespace.sh must tell "no violation found" (clean) apart from "the search
 * tool could not run" (a failure), in both of its modes: a Git work tree and a plain copy.
 */
final class CheckWhitespaceScriptTest extends TestCase
{
    private string $root;
    private string $package;
    private string $shims;
    private string $realGit;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/verification-ws-' . bin2hex(random_bytes(4));
        $this->package = $this->root . '/package';
        $this->shims = $this->root . '/shims';
        mkdir($this->package . '/scripts', 0777, true);
        mkdir($this->shims);
        copy(dirname(__DIR__, 3) . '/scripts/check-whitespace.sh', $this->package . '/scripts/check-whitespace.sh');
        chmod($this->package . '/scripts/check-whitespace.sh', 0755);
        file_put_contents($this->package . '/clean.txt', "no trailing blanks\n");

        $git = ProcessRunner::run(['bash', '-c', 'command -v git'], null, ['PATH' => (string) getenv('PATH')]);
        $this->realGit = trim($git['stdout']);
        self::assertNotSame('', $this->realGit, 'git is required to run the Git work tree cases of this test.');
    }

    protected function tearDown(): void
    {
        ProcessRunner::run(['rm', '-rf', $this->root], null, ['PATH' => (string) getenv('PATH')]);
    }

    public function testACleanPlainCopyPasses(): void
    {
        self::assertSame(0, $this->check()['status']);
    }

    public function testAViolationInAPlainCopyFails(): void
    {
        file_put_contents($this->package . '/dirty.txt', "trailing blank \n");

        $result = $this->check();

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('Trailing whitespace found', $result['stderr']);
    }

    public function testASearchToolFailureInAPlainCopyIsNotAPass(): void
    {
        $this->shim('grep', 'exit 2');

        $result = $this->check();

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('could not run', $result['stderr']);
    }

    public function testACleanGitWorkTreePasses(): void
    {
        $this->initGit();

        self::assertSame(0, $this->check()['status']);
    }

    public function testAViolationInAGitWorkTreeFails(): void
    {
        file_put_contents($this->package . '/dirty.txt', "trailing blank \n");
        $this->initGit();

        self::assertSame(1, $this->check()['status']);
    }

    public function testASearchToolFailureInAGitWorkTreeIsNotAPass(): void
    {
        $this->initGit();
        $this->shim('git', 'if [ "$1" = "grep" ]; then exit 2; fi; exec ' . escapeshellarg($this->realGit) . ' "$@"');

        $result = $this->check();

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('could not run', $result['stderr']);
    }

    private function initGit(): void
    {
        foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.email=a@b', '-c', 'user.name=t', 'commit', '-qm', 'i']] as $args) {
            $result = ProcessRunner::run([$this->realGit, ...$args], $this->package, ['PATH' => (string) getenv('PATH'), 'HOME' => $this->root]);
            self::assertSame(0, $result['status'], $result['stderr']);
        }
    }

    private function shim(string $name, string $body): void
    {
        file_put_contents($this->shims . '/' . $name, "#!/usr/bin/env bash\n" . $body . "\n");
        chmod($this->shims . '/' . $name, 0755);
    }

    /** @return array{status: int, stdout: string, stderr: string} */
    private function check(): array
    {
        return ProcessRunner::run(
            ['bash', $this->package . '/scripts/check-whitespace.sh'],
            $this->package,
            ['PATH' => $this->shims . ':' . (string) getenv('PATH'), 'HOME' => $this->root],
        );
    }
}
