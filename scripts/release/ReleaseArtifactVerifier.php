<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling\Release;

use RuntimeException;

/**
 * Release Artifact Verification, the mechanical part (CI_WORKFLOW_STANDARD 2.5): builds the `git archive` and the
 * `composer archive` of one commit and checks both against that commit and against the exact target version.
 */
final readonly class ReleaseArtifactVerifier
{
    /** Every tracked file in these directories must be in both archives. */
    private const array COMPLETE_DIRECTORIES = ['src/', 'schema/', 'examples/'];

    private const string SECRET_NAME = '~(?:^|/)(?:\.env[^/]*|auth\.json|id_(?:rsa|dsa|ecdsa|ed25519)|\.idea|\.vscode|\.DS_Store)(?:/|$)|\.(?:key|pem|pfx|p12)$~i';

    private const string PRIVATE_KEY = '/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----/';

    public function __construct(private string $root) {}

    /**
     * @return array{
     *     package: string, target: string, sha: string, tree: string, mechanical: 'PASS'|'FAIL',
     *     components: array<string, array{status: 'PASS'|'FAIL', problems: list<string>}>,
     *     leadReview: list<string>,
     *     archives: array<string, array{sha256: string, files: array<string, string>}>,
     *     tools: array<string, string>,
     * }
     * @throws RuntimeException When the check could not be made; there is no evidence then.
     */
    public function verify(ReleaseTarget $target, string $sha): array
    {
        $workspace = Workspace::create();

        try {
            $this->requireTheCommitItself($workspace, $target, $sha);
            $tracked = $this->trackedFiles($workspace, $sha);
            $problems = array_fill_keys(ReleasePresentation::MECHANICAL, []);
            $archives = [];

            foreach ($this->buildArchives($workspace, $sha) as $label => $archive) {
                $directory = $workspace->directory($label);
                $workspace->output(['tar', '-xf', $archive, '-C', $directory], $workspace->path);
                $files = Workspace::files($directory);
                $archives[$label] = ['sha256' => (string) hash_file('sha256', $archive), 'files' => Workspace::hashes($files)];

                foreach ($this->archiveProblems($workspace, $directory, $files, $tracked) as $obligation => $found) {
                    foreach ($found as $problem) {
                        $problems[$obligation][] = $label . ' archive: ' . $problem;
                    }
                }

                // Both archives carry the bytes of the commit (RP-DIST), so the documents are read once.
                if ($label === 'git') {
                    foreach (ReleasePresentation::problems($target, $files) as $obligation => $found) {
                        array_push($problems[$obligation], ...$found);
                    }
                }
            }

            $different = array_keys(array_diff_key($archives['git']['files'], $archives['composer']['files']) + array_diff_key($archives['composer']['files'], $archives['git']['files']));

            if ($different !== []) {
                $problems['RP-DIST'][] = 'the two archives do not ship the same files: ' . implode(', ', $different);
            }

            return [
                'package' => ReleaseTarget::PACKAGE,
                'target' => $target->version,
                'sha' => $sha,
                'tree' => $workspace->output(['git', 'rev-parse', $sha . '^{tree}'], $this->root),
                'mechanical' => array_filter($problems) === [] ? 'PASS' : 'FAIL',
                'components' => array_map(static fn(array $found): array => ['status' => $found === [] ? 'PASS' : 'FAIL', 'problems' => $found], $problems),
                'leadReview' => ReleasePresentation::LEAD_REVIEW,
                'archives' => $archives,
                'tools' => [
                    'git' => $workspace->output(['git', '--version'], $this->root),
                    'composer' => strtok($workspace->output(['composer', '--version', '--no-ansi'], $workspace->path), "\n") ?: 'unknown',
                    'php' => PHP_VERSION,
                ],
            ];
        } finally {
            $workspace->remove();
        }
    }

    /**
     * The verifier is part of the candidate, so it runs from a checkout of that commit with no local change. A tag of
     * the target on another commit means the version is taken.
     */
    private function requireTheCommitItself(Workspace $workspace, ReleaseTarget $target, string $sha): void
    {
        if ($workspace->output(['git', 'rev-parse', '--verify', 'HEAD^{commit}'], $this->root) !== $sha) {
            throw new RuntimeException('The checkout is not at ' . $sha . '. Check that commit out and run its own verifier.');
        }

        if ($workspace->output(['git', 'status', '--porcelain', '--untracked-files=no'], $this->root) !== '') {
            throw new RuntimeException('The checkout has local changes to tracked files.');
        }

        $tag = $workspace->run(['git', 'rev-parse', '--verify', '--quiet', 'refs/tags/' . $target->tag() . '^{commit}'], $this->root);

        if ($tag['status'] === 0 && trim($tag['stdout']) !== $sha) {
            throw new RuntimeException(sprintf('The tag %s exists on another commit (%s). A version is never moved.', $target->tag(), trim($tag['stdout'])));
        }
    }

    /** @return array<string, string> Git blob id by path. */
    private function trackedFiles(Workspace $workspace, string $sha): array
    {
        $files = [];

        foreach (explode("\0", rtrim($workspace->output(['git', 'ls-tree', '-r', '-z', $sha], $this->root), "\0")) as $entry) {
            if (preg_match('/\A(\d{6}) \w+ ([0-9a-f]+)\t(.+)\z/s', $entry, $match) !== 1) {
                throw new RuntimeException('Cannot read the file list of ' . $sha);
            }

            if (!in_array($match[1], ['100644', '100755'], true)) {
                throw new RuntimeException($match[3] . ' is a symbolic link or a submodule: an archive would not carry its content.');
            }

            $files[$match[3]] = $match[2];
        }

        return $files;
    }

    /**
     * Both archives are built in a clean clone of the commit, where no local Git attribute or untracked file exists.
     *
     * @return array{git: string, composer: string} Path by kind.
     */
    private function buildArchives(Workspace $workspace, string $sha): array
    {
        $source = $workspace->path . '/source';
        $workspace->output(['git', 'clone', '--quiet', '--shared', '--no-checkout', '--', $this->root, $source], $workspace->path);
        $workspace->output(['git', 'checkout', '--quiet', '--detach', $sha], $source);
        $workspace->output(['git', 'archive', '--format=tar', '--output=' . $workspace->path . '/git.tar', $sha], $source);
        $workspace->output(['composer', 'archive', '--no-plugins', '--no-scripts', '--format=tar', '--dir=' . $workspace->path, '--file=composer'], $source);

        return ['git' => $workspace->path . '/git.tar', 'composer' => $workspace->path . '/composer.tar'];
    }

    /**
     * @param array<string, string> $files Contents by path.
     * @param array<string, string> $tracked Blob id by path.
     * @return array{RP-FILES: list<string>, RP-DIST: list<string>}
     */
    private function archiveProblems(Workspace $workspace, string $directory, array $files, array $tracked): array
    {
        $problems = self::contentProblems($workspace, $this->root, $directory);

        foreach (array_keys($tracked) as $path) {
            $mustShip = $path === 'DEPRECATIONS.md' || array_filter(self::COMPLETE_DIRECTORIES, static fn(string $prefix): bool => str_starts_with($path, $prefix)) !== [];

            if ($mustShip && !isset($files[$path])) {
                $problems['RP-FILES'][] = 'missing: ' . $path;
            }
        }

        foreach ($files as $path => $contents) {
            if (!isset($tracked[$path])) {
                $problems['RP-DIST'][] = 'not a file of the commit: ' . $path;
            } elseif (sha1('blob ' . strlen($contents) . "\0" . $contents) !== $tracked[$path]) {
                $problems['RP-DIST'][] = 'differs from the commit: ' . $path;
            }

            if (preg_match(self::SECRET_NAME, $path) === 1 || preg_match(self::PRIVATE_KEY, $contents) === 1) {
                $problems['RP-DIST'][] = 'looks like a secret or a machine-specific file: ' . $path;
            }
        }

        return $problems;
    }

    /**
     * The required and the prohibited paths have one list, in `scripts/check-archive-content.php`.
     *
     * @return array{RP-FILES: list<string>, RP-DIST: list<string>}
     */
    public static function contentProblems(Workspace $workspace, string $root, string $directory): array
    {
        $check = $workspace->run([PHP_BINARY, $root . '/scripts/check-archive-content.php', $directory], $workspace->path);
        $lines = array_values(array_filter(explode("\n", trim($check['stderr']))));

        if ($check['status'] > 1 || ($check['status'] === 0) !== ($lines === [])) {
            throw new RuntimeException('scripts/check-archive-content.php did not run: ' . trim($check['stderr']));
        }

        $missing = array_values(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'missing required: ')));

        return ['RP-FILES' => $missing, 'RP-DIST' => array_values(array_diff($lines, $missing))];
    }
}
