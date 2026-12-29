<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * A temporary directory and the only way the release tools run other programs: with an environment built here, so that
 * no Composer or Git setting, cache or credential of the machine can change what is verified.
 */
final readonly class Workspace
{
    private function __construct(public string $path) {}

    public static function create(): self
    {
        $path = sys_get_temp_dir() . '/php-verification-release-' . bin2hex(random_bytes(8));

        if (!mkdir($path, 0o700)) {
            throw new RuntimeException('Cannot create a temporary directory.');
        }

        return new self($path);
    }

    /** @throws RuntimeException When the directory is still there afterwards. */
    public function remove(): void
    {
        $this->run(['rm', '-rf', '--', $this->path], dirname($this->path));

        if (file_exists($this->path)) {
            throw new RuntimeException('Cannot remove the temporary directory ' . $this->path);
        }
    }

    public function directory(string $name): string
    {
        $directory = $this->path . '/' . $name;

        if (!mkdir($directory, 0o700)) {
            throw new RuntimeException('Cannot create ' . $directory);
        }

        return $directory;
    }

    /**
     * @param list<string> $command
     * @return array{status: int, stdout: string, stderr: string}
     */
    public function run(array $command, string $directory): array
    {
        $stdout = tmpfile();
        $stderr = tmpfile();

        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Cannot create a temporary file.');
        }

        $process = proc_open($command, [['file', '/dev/null', 'r'], $stdout, $stderr], $pipes, $directory, [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->path,
            'LC_ALL' => 'C',
            'COMPOSER_HOME' => $this->path . '/composer-home',
            'COMPOSER_CACHE_DIR' => $this->path . '/composer-cache',
            'COMPOSER_NO_INTERACTION' => '1',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_NO_REPLACE_OBJECTS' => '1',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_TERMINAL_PROMPT' => '0',
            'XDEBUG_MODE' => 'off',
        ]);

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start ' . $command[0]);
        }

        $status = proc_close($process);

        return ['status' => $status, 'stdout' => self::contents($stdout), 'stderr' => self::contents($stderr)];
    }

    /**
     * @param list<string> $command
     * @throws RuntimeException When the command fails.
     */
    public function output(array $command, string $directory): string
    {
        $result = $this->run($command, $directory);

        if ($result['status'] !== 0) {
            throw new RuntimeException(sprintf('`%s` failed (%d): %s', implode(' ', $command), $result['status'], trim($result['stderr'])));
        }

        return trim($result['stdout']);
    }

    /**
     * The regular files under a directory, by relative path in byte order.
     *
     * @return array<string, string> Contents by path.
     * @throws RuntimeException On a symbolic link or any other kind of entry: a package ships files only.
     */
    public static function files(string $directory): array
    {
        if (!is_dir($directory) || is_link($directory)) {
            throw new RuntimeException($directory . ' is not a directory.');
        }

        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            $path = substr($entry->getPathname(), strlen($directory) + 1);

            if ($entry->isLink() || (!$entry->isDir() && !$entry->isFile())) {
                throw new RuntimeException($path . ' is not a regular file.');
            }

            if ($entry->isFile()) {
                $files[$path] = self::read($entry->getPathname());
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    public static function read(string $path): string
    {
        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }

        return $contents;
    }

    /**
     * @param array<string, string> $files
     * @return array<string, string> SHA-256 by path.
     */
    public static function hashes(array $files): array
    {
        return array_map(static fn(string $contents): string => hash('sha256', $contents), $files);
    }

    /** @param resource $stream */
    private static function contents(mixed $stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
