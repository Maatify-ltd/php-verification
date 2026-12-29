<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Release;

use Maatify\Verification\Tests\Support\ProcessRunner;
use Maatify\Verification\Tooling\Release\ReleasePresentation;
use Maatify\Verification\Tooling\Release\ReleaseTarget;
use PHPUnit\Framework\Assert;

require_once dirname(__DIR__, 3) . '/scripts/release/bootstrap.php';

/**
 * A throwaway Git repository shaped like this package and prepared for one release, with its own copy of the release
 * tools, and a local Composer channel that can serve it. Nothing here reads the live documents, a live tag or the network.
 */
final class ReleaseFixture
{
    public const string TARGET = '1.0.0-rc.1';

    private int $published = 0;

    private function __construct(public readonly string $directory, public readonly string $root) {}

    /** @param array<string, string|null> $changes Contents by path over the sound release; null leaves the file out. */
    public static function create(array $changes = []): self
    {
        $directory = (string) realpath(sys_get_temp_dir()) . '/release-fixture-' . bin2hex(random_bytes(6));
        $fixture = new self($directory, $directory . '/package');
        mkdir($fixture->root, 0o755, true);
        mkdir($directory . '/tmp');

        foreach (['check-archive-content.php', ...array_map(static fn(string $path): string => 'release/' . basename($path), glob(self::scripts() . '/release/*.php') ?: [])] as $script) {
            self::put($fixture->root . '/scripts/' . $script, (string) file_get_contents(self::scripts() . '/' . $script));
        }

        foreach ([...self::soundFiles(), ...$changes] as $path => $contents) {
            if ($contents !== null) {
                self::put($fixture->root . '/' . $path, $contents);
            }
        }

        $fixture->git('init', '-q', '-b', 'main');
        $fixture->commit();

        return $fixture;
    }

    /** @return array<string, string> The documents and files of a release that has no defect. */
    public static function soundFiles(): array
    {
        $lines = ReleasePresentation::requiredLines(ReleaseTarget::parse(self::TARGET));

        return [
            'composer.json' => self::manifest(),
            'README.md' => "# Example\n\n" . implode("\n\n", [...$lines['RP-ID-TARGET']['lines'], ...$lines['RP-INSTALL']['lines']]) . "\n",
            'SECURITY.md' => "# Security\n\n" . $lines['RP-SEC-LIFECYCLE']['lines'][0] . "\n",
            'CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [" . self::TARGET . "]\n\n- First release.\n",
            'LICENSE' => "Example\n",
            'VERIFICATION_PACKAGE_REFERENCE.md' => "# Reference\n",
            'llms.txt' => "# Example\n",
            'docs/guides/USAGE_GUIDE.md' => "# Guide\n",
            'schema/001.sql' => "SELECT 1;\n",
            'examples/01.php' => "<?php\n",
            'src/A.php' => "<?php\n",
            'src/B.php' => "<?php\n",
            'AGENTS.md' => "Development only.\n",
            '.gitattributes' => "/AGENTS.md export-ignore\n/scripts/release export-ignore\n",
        ];
    }

    /** @param array<string, mixed> $changes */
    public static function manifest(array $changes = []): string
    {
        return json_encode([
            'name' => ReleaseTarget::PACKAGE,
            'type' => 'library',
            'license' => 'proprietary',
            'autoload' => ['psr-4' => ['Maatify\\Verification\\' => 'src/']],
            ...$changes,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        file_put_contents($path, $contents);
    }

    public function commit(): string
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '-q', '--allow-empty', '-m', 'release');

        return $this->sha();
    }

    public function sha(): string
    {
        return $this->git('rev-parse', 'HEAD');
    }

    public function git(string ...$arguments): string
    {
        $result = ProcessRunner::run(['git', ...array_values($arguments)], $this->root, ['PATH' => (string) getenv('PATH'), 'HOME' => $this->directory]);
        Assert::assertSame(0, $result['status'], 'git ' . implode(' ', $arguments) . ': ' . $result['stderr']);

        return trim($result['stdout']);
    }

    /**
     * Runs the fixture's own copy of a release command.
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    public function command(string $script, string ...$arguments): array
    {
        return ProcessRunner::run([PHP_BINARY, 'scripts/release/' . $script, ...array_values($arguments)], $this->root, [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->directory,
            'TMPDIR' => $this->directory . '/tmp',
        ]);
    }

    /**
     * Serves the commit as the target version from a local Composer repository, as a registry does.
     *
     * @param array<string, string|null> $served Files the served archive has instead; null leaves the file out.
     * @param array<string, mixed> $metadata Replaces keys of the version's metadata; null removes a key.
     * @return string The URL of the channel.
     */
    public function publish(array $served = [], array $metadata = []): string
    {
        $channel = $this->directory . '/channel-' . ++$this->published;
        mkdir($channel);
        $archived = $channel . '/content';
        ProcessRunner::run(['git', 'clone', '-q', $this->root, $archived], $this->directory, ['PATH' => (string) getenv('PATH')]);
        $content = new self($this->directory, $archived);

        foreach ($served as $path => $contents) {
            $contents === null ? unlink($archived . '/' . $path) : self::put($archived . '/' . $path, $contents);
        }

        $content->commit();
        $content->git('archive', '--format=zip', '--prefix=package/', '--output=' . $channel . '/dist.zip', 'HEAD');

        $name = is_string($metadata['version'] ?? null) ? $metadata['version'] : 'v' . self::TARGET;
        $version = array_filter([
            'name' => ReleaseTarget::PACKAGE,
            'version' => $name,
            'type' => 'library',
            'dist' => ['type' => 'zip', 'url' => 'file://' . $channel . '/dist.zip', 'reference' => $this->sha()],
            'source' => ['type' => 'git', 'url' => $this->root, 'reference' => $this->sha()],
            ...$metadata,
        ], static fn(mixed $value): bool => $value !== null);
        file_put_contents($channel . '/packages.json', json_encode(['packages' => [ReleaseTarget::PACKAGE => [$name => $version]]], JSON_THROW_ON_ERROR));

        return 'file://' . $channel;
    }

    public function remove(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    private static function scripts(): string
    {
        return dirname(__DIR__, 3) . '/scripts';
    }
}
