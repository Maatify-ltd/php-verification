<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling\Release;

use Throwable;

/**
 * Published Artifact Verification (CI_WORKFLOW_STANDARD 2.6): installs the exact version from the distribution channel
 * into a new project and compares every installed file with the evidence retained when the version was qualified.
 *
 * It proves what the channel serves. It is not a runtime test, and it does not decide whether the version is published.
 */
final readonly class PublishedArtifactVerifier
{
    private const string PACKAGIST = 'https://repo.packagist.org';

    /** @param string|null $dependencies The Composer repository of the dependencies; null when there are none to find. */
    public function __construct(private string $root, private ?string $dependencies = self::PACKAGIST) {}

    /**
     * @param string $channel The URL of the approved channel: a Composer repository, or a Git repository (`….git`).
     * @return array<string, mixed> The report. `integrity` is `PASS` or `NOT PASS`; `cause` and `problem` say why not.
     */
    public function verify(ReleaseTarget $target, string $sha, string $channel, string $evidence, string $evidenceSha256): array
    {
        $report = [
            'package' => ReleaseTarget::PACKAGE,
            'target' => $target->version,
            'tag' => $target->tag(),
            'sha' => $sha,
            'channel' => $channel,
            'evidenceSha256' => $evidenceSha256,
            'integrity' => 'NOT PASS',
            'cause' => 'undetermined',
            'problem' => 'not finished',
        ];
        $workspace = null;

        try {
            $workspace = Workspace::create();
            $report['verifier'] = $workspace->output(['git', 'rev-parse', '--verify', 'HEAD^{commit}'], $this->root);
            $retained = $this->qualifiedRelease($workspace, $target, $sha, $evidence, $evidenceSha256);
            $project = $this->consumerProject($workspace, $target, $channel);
            $report['composer'] = strtok($workspace->output(['composer', '--version', '--no-ansi'], $project), "\n");
            $report['controls'] = ['installPreference' => 'dist', 'plugins' => false, 'scripts' => false, 'homeAndCache' => 'new and empty'];

            self::composer($workspace, $project, ['update', '--no-install', '--no-audit']);
            $resolved = self::package($project . '/composer.lock');
            $report['resolved'] = self::identity($resolved);
            self::requireTheRelease($resolved, $target, $sha);

            self::composer($workspace, $project, ['install', '--prefer-dist']);
            $installed = self::package($project . '/vendor/composer/installed.json');
            $report['installed'] = [...self::identity($installed), 'mode' => $installed['installation-source'] ?? null, 'path' => 'vendor/' . ReleaseTarget::PACKAGE];
            self::requireTheRelease($installed, $target, $sha);

            if (($installed['installation-source'] ?? null) !== 'dist' || ($installed['install-path'] ?? null) !== '../' . ReleaseTarget::PACKAGE) {
                throw PublicationFault::channel('Composer did not install the version from its dist archive.');
            }

            $directory = $project . '/vendor/' . ReleaseTarget::PACKAGE;
            $files = Workspace::files($directory);
            $report['content'] = $content = self::compare($retained->files, Workspace::hashes($files));

            if ([...$content['missing'], ...$content['changed'], ...$content['unexpected']] !== []) {
                throw PublicationFault::channel('The installed files are not the qualified files.');
            }

            $this->requireSoundContent($workspace, $target, $directory, $files);
            $report = [...$report, 'integrity' => 'PASS', 'cause' => null, 'problem' => null];
        } catch (PublicationFault $fault) {
            $report = [...$report, 'cause' => $fault->cause, 'problem' => $fault->getMessage()];
        } catch (Throwable $exception) {
            $report['problem'] = $exception->getMessage();
        }

        try {
            $workspace?->remove();
        } catch (Throwable $exception) {
            $report = [...$report, 'integrity' => 'NOT PASS', 'cause' => 'undetermined', 'problem' => trim(($report['problem'] ?? '') . ' ' . $exception->getMessage())];
        }

        return $report;
    }

    /** The tag of the version is the qualified commit, and the evidence is the accepted one for it. */
    private function qualifiedRelease(Workspace $workspace, ReleaseTarget $target, string $sha, string $evidence, string $evidenceSha256): RetainedEvidence
    {
        $tag = $workspace->run(['git', 'rev-parse', '--verify', '--quiet', 'refs/tags/' . $target->tag() . '^{commit}'], $this->root);

        if ($tag['status'] !== 0 || trim($tag['stdout']) !== $sha) {
            throw PublicationFault::undetermined(sprintf('The tag %s is not at the qualified commit here (%s). Fetch the tags, then compare.', $target->tag(), trim($tag['stdout']) ?: 'no such tag'));
        }

        return RetainedEvidence::accept($evidence, $evidenceSha256, $target, $sha, $workspace->output(['git', 'rev-parse', $sha . '^{tree}'], $this->root));
    }

    /** A new project that can find the package in the given channel only. */
    private function consumerProject(Workspace $workspace, ReleaseTarget $target, string $channel): string
    {
        $repositories = [['type' => str_ends_with($channel, '.git') ? 'vcs' : 'composer', 'url' => $channel]];

        if ($this->dependencies !== null && $this->dependencies !== $channel) {
            $repositories[] = ['type' => 'composer', 'url' => $this->dependencies, 'exclude' => [ReleaseTarget::PACKAGE]];
        }

        $project = $workspace->directory('consumer');
        file_put_contents($project . '/composer.json', json_encode([
            'require' => [ReleaseTarget::PACKAGE => $target->version],
            'repositories' => [...$repositories, ['packagist.org' => false]],
            'config' => ['preferred-install' => 'dist', 'allow-plugins' => false],
        ], JSON_THROW_ON_ERROR));

        return $project;
    }

    /** @param list<string> $arguments */
    private static function composer(Workspace $workspace, string $project, array $arguments): void
    {
        $result = $workspace->run(['composer', ...$arguments, '--no-dev', '--no-plugins', '--no-scripts', '--no-progress', '--no-ansi'], $project);

        if ($result['status'] !== 0) {
            throw PublicationFault::undetermined(sprintf('`composer %s` failed (%d): %s', $arguments[0], $result['status'], trim($result['stderr'])));
        }
    }

    /**
     * @return array<array-key, mixed> The one entry of the package in a Composer lock or `installed.json` file.
     */
    private static function package(string $file): array
    {
        $data = json_decode(Workspace::read($file), true);
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
        $matches = array_values(array_filter($packages, static fn(mixed $package): bool => is_array($package) && ($package['name'] ?? null) === ReleaseTarget::PACKAGE));

        if (count($matches) !== 1) {
            throw PublicationFault::undetermined(sprintf('%s lists the package %d times, not once.', basename($file), count($matches)));
        }

        return $matches[0];
    }

    /**
     * @param array<array-key, mixed> $package
     * @return array{version: mixed, dist: array<string, mixed>|null, source: array<string, mixed>|null}
     */
    private static function identity(array $package): array
    {
        $delivery = static fn(mixed $entry): ?array => is_array($entry)
            ? ['type' => $entry['type'] ?? null, 'url' => $entry['url'] ?? null, 'reference' => $entry['reference'] ?? null]
            : null;

        return ['version' => $package['version'] ?? null, 'dist' => $delivery($package['dist'] ?? null), 'source' => $delivery($package['source'] ?? null)];
    }

    /** @param array<array-key, mixed> $package */
    private static function requireTheRelease(array $package, ReleaseTarget $target, string $sha): void
    {
        $identity = self::identity($package);

        if (!$target->isVersion($identity['version'])) {
            throw PublicationFault::channel('The channel resolved another version than ' . $target->version . '.');
        }

        if ($identity['dist'] === null) {
            throw PublicationFault::channel('The channel offers no dist archive. Source-only delivery needs a prior Owner decision (COMPOSER_PACKAGE_STANDARD 26.1), and none exists.');
        }

        if ($identity['dist']['reference'] !== $sha || ($identity['source'] !== null && $identity['source']['reference'] !== $sha)) {
            throw PublicationFault::channel('The channel does not point at the qualified commit.');
        }
    }

    /**
     * @param array<string, string> $qualified SHA-256 by path.
     * @param array<string, string> $installed SHA-256 by path.
     * @return array{missing: list<string>, changed: list<string>, unexpected: list<string>, files: array<string, string>}
     */
    private static function compare(array $qualified, array $installed): array
    {
        $changed = array_filter(array_intersect_key($installed, $qualified), static fn(string $hash, string $path): bool => $hash !== $qualified[$path], ARRAY_FILTER_USE_BOTH);

        return [
            'missing' => array_keys(array_diff_key($qualified, $installed)),
            'changed' => array_keys($changed),
            'unexpected' => array_keys(array_diff_key($installed, $qualified)),
            'files' => $installed,
        ];
    }

    /**
     * The installed files are the qualified ones. A problem found here was missed at qualification, so it is in the
     * published content itself.
     *
     * @param array<string, string> $files Contents by path.
     */
    private function requireSoundContent(Workspace $workspace, ReleaseTarget $target, string $directory, array $files): void
    {
        $problems = array_merge(
            ...array_values(ReleaseArtifactVerifier::contentProblems($workspace, $this->root, $directory)),
            ...array_values(ReleasePresentation::problems($target, $files)),
        );

        if ($problems !== []) {
            throw PublicationFault::content('The published content is defective: ' . implode('; ', $problems));
        }
    }
}
