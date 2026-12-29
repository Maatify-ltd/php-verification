<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling\Release;

/** The evidence of a passed Release Artifact Verification, accepted only for the release it was made for. */
final readonly class RetainedEvidence
{
    /** @param non-empty-array<string, string> $files SHA-256 by path, of the archive a tag serves (`git archive`). */
    private function __construct(public string $sha256, public array $files) {}

    /**
     * @param string $sha256 The hash that the Lead's acceptance record names.
     * @throws PublicationFault When the evidence is another file, for another release, or not a complete pass.
     */
    public static function accept(string $json, string $sha256, ReleaseTarget $target, string $sha, string $tree): self
    {
        if (!hash_equals($sha256, hash('sha256', $json))) {
            throw PublicationFault::undetermined('The evidence file does not have the accepted SHA-256.');
        }

        $evidence = json_decode($json, true);

        if (!is_array($evidence)) {
            throw PublicationFault::undetermined('The evidence file is not a JSON object.');
        }

        foreach (['package' => ReleaseTarget::PACKAGE, 'target' => $target->version, 'sha' => $sha, 'tree' => $tree, 'mechanical' => 'PASS'] as $key => $value) {
            if (($evidence[$key] ?? null) !== $value) {
                throw PublicationFault::undetermined(sprintf('The evidence does not say `%s`: "%s".', $key, $value));
            }
        }

        $components = is_array($evidence['components'] ?? null) ? $evidence['components'] : [];

        foreach (ReleasePresentation::MECHANICAL as $obligation) {
            $component = $components[$obligation] ?? null;

            if (!is_array($component) || ($component['status'] ?? null) !== 'PASS' || ($component['problems'] ?? null) !== []) {
                throw PublicationFault::undetermined('The evidence has no pass for ' . $obligation . '.');
            }
        }

        $archives = is_array($evidence['archives'] ?? null) ? $evidence['archives'] : [];
        $git = is_array($archives['git'] ?? null) ? $archives['git'] : [];
        $files = [];

        foreach (is_array($git['files'] ?? null) ? $git['files'] : [] as $path => $hash) {
            if (!is_string($path) || !is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                throw PublicationFault::undetermined('The evidence has a malformed file hash.');
            }

            $files[$path] = $hash;
        }

        if ($files === []) {
            throw PublicationFault::undetermined('The evidence has no file hashes of the git archive.');
        }

        return new self($sha256, $files);
    }
}
