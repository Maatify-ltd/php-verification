#!/usr/bin/env php
<?php

/**
 * Maatify Governance Context - Deterministic Read-Only Helper
 *
 * Exposes mechanically knowable repository and standards adoption state.
 *
 * Strictly read-only: no network access, no filesystem mutation, no Git write operations.
 * Deterministic JSON output with stable key ordering.
 *
 * Supported modes:
 *  - "canonical-source": Maatify-ltd/php-engineering-standards repository.
 *  - "selective-adoption": Consumer repository with a single usable STANDARDS_MANIFEST.md.
 *  - "skill-assets" validation: canonical Skill identities, Claude routes, numbered references, and observable workflow dependencies.
 */

declare(strict_types=1);

namespace Maatify\Standards\Tooling;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

final class GovernanceContextHelper
{
    /**
     * Authoritative path: github.com/maatify-ltd/php-engineering-standards.
     * The former github.com/maatify path is retained only as a legacy alias so that historical
     * manifests and local clones that still record it keep verifying; no behavior depends on the order.
     */
    private const CANONICAL_REPOSITORY_IDENTITIES = [
        'github.com/maatify/php-engineering-standards',
        'github.com/maatify-ltd/php-engineering-standards',
    ];

    private const CONTEXT_SKILL = 'maatify-standards-context-lifecycle';
    private const GUIDE_PATH = 'docs/AGENT_OPERATIONAL_SKILLS_AR.md';
    private const INLINE_CODE_SPAN = '(?<!`)(`+)(?!`)[^\r\n]*?(?<!`)\1(?!`)';
    private const MARKDOWN_LINK = '\[[^\]\r\n]*\](?:\([^\r\n)]*\)|\[[^\]\r\n]*\])|<[A-Za-z][A-Za-z0-9+.-]*:[^<>\s]+>';
    private const ROOT_WORKFLOWS = [
        'maatify-engineering-execution',
        'maatify-lead-engineering-review',
        'maatify-strict-release-acceptance',
    ];
    // Raw blobs from 9fbd25f, 608c960 and 5a0cb30/9fc019d. The exact default/alternate
    // source and the pinned hash are independently verified by the existing asset path.
    private const HISTORICAL_SKILL_HASHES = [
        '.agents/skills/maatify-standards-context-lifecycle/SKILL.md' => [
            'c2dc2e4274cda3d8618ad0d72867c2e21a5fc5e4199c88e476876c53ecb56735',
            'e86791d1d0e865610e4d77a557b3820624446ee0272cf03a49eee16aabba204b',
            'ad2ad3fd5b1bddc1a344e7aca596aa6a72b363ada1e6036d00a2af317c9f0f97',
        ],
        '.agents/skills/maatify-strict-release-acceptance/SKILL.md' => [
            '0f84c8265bc8d261fa4a93c695bd6d813f9903b90ec7b0d2a9cf65446f6e23ed',
            '95ed8a461577bf8a55ce421111cf074edff5d7f0c98fa8893371366099a2839d',
            'e1c629c99fafac300977e75cd68077d23ea4015c837eb25023d4705c33eafc42',
        ],
        '.claude/skills/maatify-standards-context-lifecycle/SKILL.md' => [
            '96109fc0eee30348f46b565a6b64a4a51759bebabb4e4ed21e35171329f65133',
        ],
        '.claude/skills/maatify-strict-release-acceptance/SKILL.md' => [
            '1b5af34a42d5adbca1aa52e2a25cc9beaa3631ebf8b8a21cd091f8c74756fb24',
        ],
    ];

    private string $rootDir;
    private string $validationMode;
    private ?string $sourceRootDir;
    /** @var list<string> */
    private array $errors = [];

    public function __construct(string $rootDir, string $validationMode = 'reconciliation', ?string $sourceRootDir = null)
    {
        $real = realpath($rootDir);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException("Invalid repository root directory: {$rootDir}");
        }
        $this->rootDir = $real;

        if (!in_array($validationMode, ['reconciliation', 'manifest-validation', 'skill-assets'], true)) {
            throw new InvalidArgumentException("Invalid validation mode: {$validationMode}. Allowed modes: 'reconciliation', 'manifest-validation', 'skill-assets'.");
        }
        $this->validationMode = $validationMode;

        if ($sourceRootDir !== null && $sourceRootDir !== '') {
            $realSource = realpath($sourceRootDir);
            $this->sourceRootDir = $realSource !== false && is_dir($realSource) ? $realSource : $sourceRootDir;
        } else {
            $this->sourceRootDir = null;
        }
    }

    /**
     * Resolves the Git repository root by walking upward from the current working directory,
     * or by validating an explicitly supplied root directory.
     */
    public static function resolveRepositoryRoot(?string $explicitRoot = null): ?string
    {
        if ($explicitRoot !== null && $explicitRoot !== '') {
            $real = realpath($explicitRoot);
            if ($real === false || !is_dir($real)) {
                return null;
            }
            if (is_dir($real . '/.git') || is_file($real . '/.git')) {
                return $real;
            }
            return null;
        }

        $dir = getcwd() ?: '.';
        $dir = realpath($dir) ?: $dir;

        while (true) {
            if (is_dir($dir . '/.git') || is_file($dir . '/.git')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                // Reached filesystem root without finding .git
                break;
            }
            $dir = $parent;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function inspect(): array
    {
        $this->errors = [];

        if ($this->validationMode === 'skill-assets') {
            return $this->inspectSkillAssets();
        }

        $manifestRelPath = $this->locateUsableManifest();
        $isCanonicalSource = $this->detectCanonicalSource();

        if ($this->validationMode === 'manifest-validation') {
            if ($this->sourceRootDir === null || $this->sourceRootDir === '') {
                $this->errors[] = 'manifest-validation-source-root-missing: --source-root is required in manifest-validation mode';
            }
            if ($manifestRelPath === null) {
                $this->errors[] = 'manifest-validation-manifest-missing: valid consumer manifest is required in manifest-validation mode';
            }
        }

        if ($this->hasErrorPrefix('ambiguous-manifest')) {
            $mode = 'unresolved';
            $data = $this->buildEmptyData();
        } elseif ($manifestRelPath !== null) {
            $mode = 'selective-adoption';
            $data = $this->inspectSelectiveAdoption($manifestRelPath);
        } elseif ($isCanonicalSource && $this->validationMode !== 'manifest-validation') {
            $mode = 'canonical-source';
            $data = $this->inspectCanonicalSource();
        } else {
            $mode = 'unresolved';
            if ($this->validationMode !== 'manifest-validation') {
                $this->errors[] = 'no-manifest-outside-canonical-source';
            }
            $data = $this->buildEmptyData();
        }

        $mechanicalStatus = count($this->errors) === 0 ? 'VALID' : 'INVALID';

        sort($this->errors);

        $result = [
            'adoption_commit' => $data['adoption_commit'] ?? null,
            'decision_index' => $data['decision_index'] ?? null,
            'errors' => $this->errors,
            'explicit_exceptions_overrides' => $data['explicit_exceptions_overrides'] ?? [],
            'governance_mode' => $mode,
            'governance_surfaces' => $data['governance_surfaces'] ?? [],
            'indexed_active_decisions' => $data['indexed_active_decisions'] ?? [],
            'manifest' => $manifestRelPath,
            'mechanical_status' => $mechanicalStatus,
            'operational_assets' => $data['operational_assets'] ?? null,
            'overall_resolution_status' => $data['overall_resolution_status'] ?? null,
            'profile_activations' => $data['profile_activations'] ?? [],
            'resolved_applicable_standards' => $data['resolved_applicable_standards'] ?? [],
            'upstream_repository' => $data['upstream_repository'] ?? null,
            'validation_mode' => $this->validationMode,
        ];

        ksort($result);

        return $result;
    }

    /** @return array{errors: list<string>, mechanical_status: string, operational_assets: list<array<string, string>>} */
    private function inspectSkillAssets(): array
    {
        $assets = [];
        if (!$this->detectCanonicalSource()) {
            $this->errors[] = 'skill-assets-requires-canonical-source';
        } else {
            $canonical = $this->discoverSkillEntries('.agents/skills');
            $adapters = $this->discoverSkillEntries('.claude/skills');

            $skills = [];
            foreach ($canonical as $name => $path) {
                $entry = $this->collectSkillEntry($path, $name, 'skill', $assets);
                if ($entry !== null) {
                    $skills[$name] = $entry + $this->parseSkillProcedure($path, $entry['body']);
                    foreach (array_keys($skills[$name]['references']) as $ref) {
                        [$target, $section] = explode('#', $ref, 2);
                        $this->verifyReferenceHeading($path, $ref, $target, $section);
                    }
                }
                if (!isset($adapters[$name])) {
                    $this->errors[] = "missing-skill-adapter: {$name}";
                }
            }
            $this->verifySkillGraph($skills, true);
            $this->verifySkillBootstrap($canonical, $skills);

            foreach ($adapters as $name => $path) {
                $entry = $this->collectSkillEntry($path, $name, 'provider-adapter', $assets);
                if (!isset($canonical[$name])) {
                    $this->errors[] = "orphan-skill-adapter: {$path}";
                }
                if ($entry !== null) {
                    $this->verifyAdapterBody($name, $entry);
                    if (isset($skills[$name]) && $entry['description'] !== $skills[$name]['description']) {
                        $this->errors[] = "skill-adapter-description-mismatch: {$path}";
                    }
                }
            }
        }

        sort($this->errors);
        return [
            'errors' => $this->errors,
            'mechanical_status' => $this->errors === [] ? 'VALID' : 'INVALID',
            'operational_assets' => $assets,
        ];
    }

    /** @param array<string, string> $canonical */
    private function verifySkillBootstrap(array $canonical, array $skills): void
    {
        $agents = $this->currentStandardMetadataText((string) file_get_contents($this->rootDir . '/AGENTS.md'));
        $agents = $this->stripInlineHtmlComments($agents);
        preg_match_all('~' . self::INLINE_CODE_SPAN . '(*SKIP)(*F)|(?<!!)\[[^]\r\n]+\]\((?<target>[^)\r\n]+)\)~', $agents, $links);
        $start = '.agents/skills/' . self::CONTEXT_SKILL . '/SKILL.md';
        foreach ([$start, self::GUIDE_PATH] as $path) {
            if (!in_array($path, $links['target'], true)) {
                $this->errors[] = "missing-skill-bootstrap-link: AGENTS.md -> {$path}";
            }
            $target = $this->rootDir . '/' . $path;
            if (!is_file($target) || realpath($target) !== $target || !is_readable($target)
                || trim((string) file_get_contents($target)) === ''
            ) {
                $this->errors[] = "missing-or-unusable-skill-bootstrap-target: {$path}";
            }
        }
        preg_match_all('~\.agents/skills/([^/\s)\x60]+)/SKILL\.md~', $agents, $agentRoutes);
        $guide = $this->rootDir . '/' . self::GUIDE_PATH;
        if (!is_file($guide) || realpath($guide) !== $guide || !is_readable($guide)) {
            return;
        }
        $guideLines = [];
        foreach ($this->markdownLines((string) file_get_contents($guide)) as [$line, $fenced]) {
            $guideLines[] = $fenced ? $line : $this->stripInlineHtmlComments($line);
        }
        $guideText = implode("\n", $guideLines);
        preg_match_all('~\b(maatify-[a-z0-9]+(?:-[a-z0-9]+)*)(\.[a-z0-9]+)?~', $guideText, $guideRoutes, PREG_SET_ORDER);
        $guideNames = [];
        foreach ($guideRoutes as $route) {
            if (($route[2] ?? '') !== '.php') {
                $guideNames[] = $route[1];
            }
        }
        foreach (['AGENTS.md' => $agentRoutes[1], self::GUIDE_PATH => $guideNames] as $file => $names) {
            foreach (array_unique($names) as $name) {
                if (!isset($canonical[$name])) {
                    $this->errors[] = "unknown-skill-bootstrap-route: {$file} -> {$name}";
                }
            }
        }
        $this->verifyGuideRoleRoutes($this->currentStandardMetadataText($guideText), $canonical, $skills);
    }

    private function stripInlineHtmlComments(string $text): string
    {
        // Preserve literal comment markers inside inline code.
        return (string) preg_replace('/' . self::INLINE_CODE_SPAN . '(*SKIP)(*F)|<!--[^\r\n]*?-->/', '', $text);
    }

    private function verifyGuideRoleRoutes(string $guide, array $canonical, array $skills): void
    {
        $keys = [];
        $covered = [];
        preg_match_all('~^\|[ \t]*\x60?route:[^\r\n]*$~m', $guide, $rows);
        foreach ($rows[0] as $line) {
            $row = $this->parsePipeTableRow(trim($line));
            if ($row === null || count($row) !== 3 || preg_match('~^\x60route:([a-z][a-z0-9]*(?:-[a-z0-9]+)*)\x60$~D', $row[0], $match) !== 1
                || preg_match_all('~\x60(maatify-[a-z0-9]+(?:-[a-z0-9]+)*)\x60~', $row[2], $names) < 1
            ) {
                $this->errors[] = "malformed-skill-guide-route: {$line}";
                continue;
            }
            $key = $match[1];
            if (isset($keys[$key])) {
                $this->errors[] = "duplicate-skill-guide-route: {$key}";
            }
            $keys[$key] = true;
            $earlier = [];
            foreach ($names[1] as $name) {
                foreach ($skills[$name]['dependencies'] ?? [] as $dependency => $required) {
                    if ($required && !isset($earlier[$dependency])) {
                        $this->errors[] = "misordered-skill-guide-dependency: {$key}: {$name} requires {$dependency} earlier";
                    }
                }
                $earlier[$name] = true;
                $covered[$name] = true;
            }
        }
        foreach (array_diff_key($canonical, $covered) as $name => $path) {
            $this->errors[] = "missing-skill-guide-route: {$name}";
        }
    }

    private function verifyAdapterBody(string $name, array $entry): void
    {
        $canonical = ".agents/skills/{$name}/SKILL.md";
        $target = "../../../{$canonical}";
        if (trim($entry['body']) !== "Open [\x60{$canonical}\x60]({$target}) from the repository root and follow its procedure.") {
            $this->errors[] = "invalid-skill-adapter: {$entry['path']} must route only to {$target}";
        }
    }

    /** @return array<string, string> */
    private function discoverSkillEntries(string $directory): array
    {
        $entries = [];
        $absolute = $this->rootDir . '/' . $directory;
        $names = is_dir($absolute) && is_readable($absolute) ? scandir($absolute) : false;
        foreach ($names ?: [] as $name) {
            if (str_starts_with($name, '.') || !is_dir($absolute . '/' . $name)) {
                continue;
            }
            if (!preg_match('/^maatify-[a-z0-9]+(?:-[a-z0-9]+)*$/D', $name) || strlen($name) > 64) {
                $this->errors[] = "invalid-skill-directory: {$directory}/{$name}";
                continue;
            }
            $entries[$name] = "{$directory}/{$name}/SKILL.md";
        }
        if ($entries === []) {
            $this->errors[] = "missing-skill-entries: {$directory}";
        }
        ksort($entries);
        return $entries;
    }

    /** @param list<array<string, string>> $assets */
    private function collectSkillEntry(string $path, string $name, string $kind, array &$assets): ?array
    {
        $file = $this->rootDir . '/' . $path;
        if (!is_file($file) || realpath($file) !== $file) {
            $this->errors[] = "missing-or-redirected-skill-entry: {$path}";
            return null;
        }
        $content = file_get_contents($file);
        $entry = $this->readSkillEntry($path, $name, $content);
        if ($entry !== null) {
            $assets[] = [
                'kind' => $kind,
                'upstream_path' => $path,
                'local_path' => $path,
                'sha256' => hash('sha256', $content),
            ];
        }
        return $entry;
    }

    private function readSkillEntry(string $path, string $name, string|false $content): ?array
    {
        if ($content === false || !preg_match('/\A---\r?\nname: ([a-z0-9-]+)\r?\ndescription: ([^\r\n]+)\r?\n---\r?\n(.*)\z/s', $content, $parts)
            || $parts[1] !== $name || trim($parts[3]) === ''
            || preg_match('/\A\p{L}.+\z/u', $parts[2]) !== 1
            || preg_match('/[ \t]#|:(?:[ \t]|$)/', $parts[2]) === 1
        ) {
            $this->errors[] = "invalid-skill-frontmatter-or-identity: {$path}";
            return null;
        }
        return ['path' => $path, 'description' => $parts[2], 'body' => $parts[3]];
    }

    /** @return array{references: array<string, bool>, dependencies: array<string, bool>, context_first: bool} */
    private function parseSkillProcedure(string $path, string $body): array
    {
        $visible = $this->currentStandardMetadataText($body);
        $parts = preg_split('/^## (Canonical references|Conditional references|Required Skills|Conditional Skills)[ \t]*$/m',
            $visible, -1, PREG_SPLIT_DELIM_CAPTURE);
        $steps = array_shift($parts);
        $seen = $references = $dependencies = [];
        $refPattern = '~^- \x60(standards/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.md#[1-9][0-9]*(?:\.[0-9]+)*)\x60$~D';
        $skillPattern = '~^- \x60(maatify-[a-z0-9]+(?:-[a-z0-9]+)*)\x60$~D';
        for ($i = 0; $i < count($parts); $i += 2) {
            $heading = $parts[$i];
            $rows = trim($parts[$i + 1]);
            if (isset($seen[$heading]) || $rows === '') {
                $this->errors[] = $heading === 'Canonical references'
                    ? "missing-or-ambiguous-skill-reference-section: {$path}"
                    : "empty-or-duplicate-skill-section: {$path}: {$heading}";
                continue;
            }
            $seen[$heading] = true;
            $isReference = str_ends_with($heading, 'references');
            foreach (explode("\n", $rows) as $row) {
                if (!preg_match($isReference ? $refPattern : $skillPattern, $row, $match)) {
                    $type = $isReference ? 'skill-reference' : 'skill-dependency';
                    $this->errors[] = "malformed-{$type}: {$path}: {$row}";
                    continue;
                }
                $item = $match[1];
                $required = !str_starts_with($heading, 'Conditional');
                if ($isReference) {
                    if (array_key_exists($item, $references)) {
                        $this->errors[] = "duplicate-skill-reference: {$path}: {$item}";
                    }
                    $references[$item] = $required;
                } else {
                    if (array_key_exists($item, $dependencies)) {
                        $this->errors[] = "duplicate-skill-dependency: {$path}: {$item}";
                    }
                    $dependencies[$item] = $required;
                }
            }
        }
        if (!isset($seen['Canonical references'])) {
            $this->errors[] = "missing-or-ambiguous-skill-reference-section: {$path}";
        }

        $calls = [];
        preg_match_all('~^- (Require|Invoke)\b[^\n]*$~m', $steps, $directives);
        foreach ($directives[0] as $line) {
            if (!preg_match('~^- (Require|Invoke) \x60(maatify-[a-z0-9]+(?:-[a-z0-9]+)*)\x60(.+)$~D', $line, $match)
                || ($match[1] === 'Require' && !str_starts_with($match[3], '.'))
                || ($match[1] === 'Invoke' && !preg_match('/^ (when|before|at|after|if) \S.+\.$/D', $match[3]))
            ) {
                $this->errors[] = "malformed-skill-invocation: {$path}: {$line}";
                continue;
            }
            $required = $match[1] === 'Require';
            if (array_key_exists($match[2], $calls) && $calls[$match[2]] !== $required) {
                $this->errors[] = "conflicting-skill-invocation: {$path}: {$match[2]}";
            }
            $calls[$match[2]] = $required;
        }
        foreach ($calls as $name => $required) {
            if (($dependencies[$name] ?? null) !== $required) {
                $this->errors[] = "undeclared-skill-invocation: {$path}: {$name}";
            }
        }
        foreach ($dependencies as $name => $required) {
            if (($calls[$name] ?? null) !== $required) {
                $this->errors[] = "unused-skill-dependency: {$path}: {$name}";
            }
        }
        $orderedSteps = preg_grep('/^(?:[ 	]*$|# )/', explode("\n", $steps), PREG_GREP_INVERT);
        $firstStep = $orderedSteps === false ? '' : (string) reset($orderedSteps);
        $contextFirst = str_starts_with($firstStep, "- Require \x60" . self::CONTEXT_SKILL . "\x60.");
        return ['references' => $references, 'dependencies' => $dependencies, 'context_first' => $contextFirst];
    }

    private function verifyReferenceHeading(string $skill, string $reference, string $target, string $section): void
    {
        $file = $this->rootDir . '/' . $target;
        if (!is_file($file) || realpath($file) !== $file) {
            $this->errors[] = "missing-or-redirected-skill-reference: {$skill}: {$target}";
            return;
        }
        $content = file_get_contents($file);
        $heading = '~^ {0,3}#{1,6}[ \t]+' . preg_quote($section, '~') . '\.?[ \t]+[^\r\n]+$~m';
        if ($content === false || preg_match_all($heading, $this->currentStandardMetadataText($content)) !== 1) {
            $this->errors[] = "missing-or-ambiguous-skill-reference-section: {$skill}: {$reference}";
        }
    }

    private function verifySkillGraph(array $skills, bool $canonical): void
    {
        foreach ($skills as $name => $skill) {
            if (!isset($skill['dependencies'])) {
                continue;
            }
            $path = $skill['path'];
            $dependencies = $skill['dependencies'];
            if (in_array($name, self::ROOT_WORKFLOWS, true)) {
                if (($dependencies[self::CONTEXT_SKILL] ?? null) !== true) {
                    $this->errors[] = "missing-skill-context-prerequisite: {$path}";
                } elseif (!$skill['context_first']) {
                    $this->errors[] = "misordered-skill-context-prerequisite: {$path}";
                }
            }
            foreach ($dependencies as $dependency => $required) {
                if ($dependency === $name) {
                    $this->errors[] = "self-skill-dependency: {$path}: {$dependency}";
                } elseif (($canonical || $required) && !isset($skills[$dependency])) {
                    $error = $canonical ? 'unknown-skill-dependency' : 'missing-pinned-required-skill';
                    $this->errors[] = "{$error}: {$path}: {$dependency}";
                }
            }
        }
        $visited = [];
        foreach (array_keys($skills) as $name) {
            $this->visitRequiredSkills($name, $skills, $visited);
        }
    }

    private function visitRequiredSkills(string $name, array $skills, array &$visited): void
    {
        if (($visited[$name] ?? null) === 'visiting') {
            $this->errors[] = "cyclic-required-skills: {$name}";
            return;
        }
        if (isset($visited[$name])) {
            return;
        }
        $visited[$name] = 'visiting';
        foreach ($skills[$name]['dependencies'] ?? [] as $dependency => $required) {
            if ($required && $dependency !== $name && isset($skills[$dependency])) {
                $this->visitRequiredSkills($dependency, $skills, $visited);
            }
        }
        $visited[$name] = 'done';
    }

    /**
     * Asset bytes have already been checked using the existing local pin and,
     * in manifest-validation, the authorized exact default or alternate source.
     */
    private function verifyPinnedSkillProcedures(array $assets, array $standards, ?array $controlAdoption, string $manifestPath): void
    {
        $skillGroups = $adapters = [];
        $byLocalPath = array_column($assets, null, 'local_path');
        foreach ($assets as $asset) {
            $upstream = $asset['upstream_path'];
            if (!preg_match('~^(\.agents|\.claude)/skills/(maatify-[a-z0-9]+(?:-[a-z0-9]+)*)/SKILL\.md$~D', $upstream, $match)) {
                continue;
            }
            $path = $asset['local_path'];
            $absolute = realpath($this->rootDir . '/' . $path);
            if ($absolute === false || !is_file($absolute) || !$this->isPathWithin($absolute, $this->rootDir)) {
                continue; // Already rejected by local pin validation.
            }
            [, $provider, $name] = $match;
            $kind = $provider === '.agents' ? 'skill' : 'provider-adapter';
            if ($asset['kind'] !== $kind) {
                $this->errors[] = "pinned-skill-kind-mismatch: {$path}: {$kind}";
                continue;
            }
            $bytes = file_get_contents($absolute);
            $historical = $bytes !== false && in_array(hash('sha256', $bytes), self::HISTORICAL_SKILL_HASHES[$upstream] ?? [], true);
            if ($historical) {
                if ($kind === 'skill') {
                    $skillGroups[$name][] = ['historical' => true, 'procedure' => null];
                }
                continue;
            }
            $entry = $this->readSkillEntry($path, $name, $bytes);
            if ($kind === 'skill') {
                $procedure = $entry === null ? null : $entry + $this->parseSkillProcedure($path, $entry['body']);
                $skillGroups[$name][] = ['historical' => false, 'procedure' => $procedure];
            } elseif ($entry !== null) {
                $this->verifyAdapterBody($name, $entry);
                $adapters[] = [$name, $entry];
            }
        }
        $skills = $this->resolvePinnedSkillIdentities($skillGroups);
        if ($skills === [] && $adapters === []) {
            return;
        }
        $this->verifySkillGraph($skills, false);
        $pinnedStandards = null;
        foreach ($skills as $skill) {
            foreach ($skill['references'] ?? [] as $reference => $required) {
                $pinnedStandards ??= $this->pinnedSkillStandards($standards, $controlAdoption, $manifestPath);
                [$upstream, $section] = explode('#', $reference, 2);
                if (isset($pinnedStandards[$upstream])) {
                    $this->verifyReferenceHeading($skill['path'], $reference, $pinnedStandards[$upstream], $section);
                } elseif ($required) {
                    $this->errors[] = "missing-pinned-skill-reference: {$skill['path']}: {$reference}";
                }
            }
        }
        foreach ($adapters as [$name, $entry]) {
            $adapterPath = $entry['path'];
            $canonicalPath = ".agents/skills/{$name}/SKILL.md";
            $prefix = dirname($adapterPath, 4);
            $targetPath = $prefix === '.' ? $canonicalPath : "{$prefix}/{$canonicalPath}";
            $target = $byLocalPath[$targetPath] ?? null;
            if (substr_count($adapterPath, '/') < 3 || ($target['kind'] ?? null) !== 'skill'
                || ($target['upstream_path'] ?? null) !== $canonicalPath
            ) {
                $this->errors[] = "invalid-pinned-skill-adapter-link: {$adapterPath} requires pinned Skill {$targetPath}";
            }
        }
    }

    /**
     * @param array<string, list<array{historical: bool, procedure: array<string, mixed>|null}>> $groups
     * @return array<string, array<string, mixed>>
     */
    private function resolvePinnedSkillIdentities(array $groups): array
    {
        $requested = [];
        foreach ($groups as $candidates) {
            foreach ($candidates as $candidate) {
                foreach (array_keys($candidate['procedure']['dependencies'] ?? []) as $dependency) {
                    $requested[$dependency] = true;
                }
            }
        }

        $skills = [];
        foreach ($groups as $name => $candidates) {
            if (count($candidates) === 1) {
                $candidate = $candidates[0];
                if ($candidate['historical'] || $candidate['procedure'] !== null) {
                    $skills[$name] = $candidate['procedure'] ?? [];
                }
                continue;
            }
            if (isset($requested[$name]) || in_array(false, array_column($candidates, 'historical'), true)) {
                $this->errors[] = "ambiguous-pinned-skill-identity: {$name}";
            }
            // Preserve identity presence for the graph without selecting any of the recorded paths.
            $skills[$name] = [];
        }
        return $skills;
    }

    /** @return array<string, string> Canonical path to recorded local path. */
    private function pinnedSkillStandards(array $standards, ?array $controlAdoption, string $manifestPath): array
    {
        $root = dirname($manifestPath);
        $prefix = $root === '.' ? '' : "{$root}/";
        $pinned = [];
        foreach ($standards as $row) {
            $local = $row['local_path'];
            if ($row['standard_id'] !== null && str_starts_with($local, $prefix . 'standards/')) {
                $pinned[substr($local, strlen($prefix))] = $local;
            }
        }
        if ($controlAdoption !== null) {
            $control = 'standards/STANDARDS_ADOPTION_STANDARD_AR.md';
            $local = $prefix . $control;
            [$version, $identity] = $controlAdoption;
            $verified = $this->verifySingleResolvedStandard($local, $version, $manifestPath, false, 'std-standards-adoption');
            $standardId = $verified['standard_id'];
            if ($identity !== null && $standardId !== null && $identity !== $standardId) {
                $this->errors[] = "standard-id-mismatch: {$local} expected {$identity} but found {$standardId}";
            } elseif ($standardId === 'std-standards-adoption') {
                $pinned[$control] = $local;
            }
        }
        return $pinned;
    }

    /** @return array{?string, ?string}|null */
    private function recordedControlAdoption(string $manifest, string $manifestPath): ?array
    {
        $paths = [];
        $identities = [];
        $versions = [];
        foreach ($this->controlInventoryRows($manifest) as $rows) {
            $members = [];
            foreach ($rows as [$path, $relativeLink, $annotation]) {
                $local = $this->normalizeResolvedStandardPath($path, $manifestPath, $relativeLink);
                if ($local === null) {
                    $this->rejectManifestInventoryRow('Pinned Adoption Control Set', $path);
                    continue;
                }
                $members[$local] = true;
                preg_match_all('/\x60(std-[a-z0-9-]+)\x60/', $annotation, $recordedIds);
                foreach ($recordedIds[1] as $identity) {
                    $identities[$local][$identity] = true;
                }
                preg_match_all('/\x60([0-9]+\.[0-9]+\.[0-9]+)\x60/', $annotation, $recordedVersions);
                foreach ($recordedVersions[1] as $version) {
                    $versions[$local][$version] = true;
                }
            }
            $keys = array_keys($members);
            sort($keys, SORT_STRING);
            $paths[] = $keys;
        }
        $conflict = 'conflicting-manifest-section: Pinned Adoption Control Set';
        foreach (array_merge(array_values($identities), array_values($versions)) as $values) {
            if (count($values) > 1) {
                $this->errors[] = $conflict;
                return null;
            }
        }
        $recordedPaths = $this->consistentManifestInventory($paths, $conflict) ?? [];
        $directory = dirname($manifestPath);
        $localControl = ($directory === '.' ? '' : "{$directory}/") . 'standards/STANDARDS_ADOPTION_STANDARD_AR.md';
        return in_array($localControl, $recordedPaths, true)
            ? [array_key_first($versions[$localControl] ?? []), array_key_first($identities[$localControl] ?? [])]
            : null;
    }

    /** @return \Generator<int, list<array{string, bool, string}>> */
    private function controlInventoryRows(string $manifest): \Generator
    {
        foreach ($this->manifestSections($manifest, '/^Pinned Adoption Control Set$/i') as $section) {
            $visible = $this->visibleMarkdownText($section);
            $fences = $this->manifestTextInventories($section);
            $rows = [];
            $declared = false;
            foreach (explode("\n", $visible) as $line) {
                $line = trim($line);
                if (!self::isManifestInventoryRow($line) || self::isManifestProseListItem($line)) {
                    continue;
                }
                $declared = true;
                if (self::isEmptyInventoryMarker($line)) {
                    continue;
                }
                if (preg_match('~^- [ \t]*(?:\x60([^\x60]+\.md)\x60|\[[^]]+\]\(([^)]+\.md)\))[ \t]*(?:—(.*))?$~D', $line, $entry)) {
                    $rows[] = [$entry[1] ?: $entry[2], $entry[1] === '', $entry[3] ?? ''];
                } else {
                    $this->rejectManifestInventoryRow('Pinned Adoption Control Set', $line);
                }
            }
            if ($declared || $fences === []) {
                yield $rows;
            }
            foreach ($fences as $inventory) {
                $rows = [];
                foreach (explode("\n", $inventory) as $path) {
                    $path = trim($path);
                    if ($path === '' || self::isEmptyInventoryMarker($path)) {
                        continue;
                    }
                    if (preg_match('~^[^\s|`]+\.md$~iD', $path)) {
                        $rows[] = [$path, false, ''];
                    } else {
                        $this->rejectManifestInventoryRow('Pinned Adoption Control Set', $path);
                    }
                }
                yield $rows;
            }
        }
    }

    /**
     * Locates a usable STANDARDS_MANIFEST.md candidate.
     * A candidate is usable only if its enclosing directory contains standards/STANDARDS_ADOPTION_STANDARD_AR.md.
     */
    private function locateUsableManifest(): ?string
    {
        $allCandidates = $this->findFilesByName($this->rootDir, 'STANDARDS_MANIFEST.md', ['.git', 'vendor', 'node_modules', 'tests', '.idea']);

        $usable = [];
        foreach ($allCandidates as $candAbs) {
            $candDir = dirname($candAbs);
            $controlFile = $candDir . '/standards/STANDARDS_ADOPTION_STANDARD_AR.md';
            if (is_file($controlFile)) {
                $usable[] = $this->toRelativePath($candAbs);
            }
        }

        if (count($usable) === 0) {
            return null;
        }

        if (count($usable) > 1) {
            $this->errors[] = 'ambiguous-manifest: multiple usable candidate manifests found (' . count($usable) . ')';
            return null;
        }

        return $usable[0];
    }

    private function detectCanonicalSource(?string $dir = null): bool
    {
        $target = $dir ?? $this->rootDir;
        $agents = $target . '/AGENTS.md';
        $adoptionStd = $target . '/standards/STANDARDS_ADOPTION_STANDARD_AR.md';
        $aiStd = $target . '/standards/ai/AI_COLLABORATION_WORKFLOW_AR.md';
        $decisionIndex = $target . '/docs/decisions/DECISIONS_INDEX.md';

        return is_file($agents) && is_file($adoptionStd) && is_file($aiStd) && is_file($decisionIndex);
    }

    private function verifyCanonicalSourceRepository(string $sourceRoot, ?string $expectedUpstreamRepo = null): bool
    {
        $real = realpath($sourceRoot);
        if ($real === false || !is_dir($real)) {
            return false;
        }

        // Must be a Git repository
        if (!is_dir($real . '/.git') && !is_file($real . '/.git')) {
            return false;
        }

        // Must have canonical governance surfaces
        if (!$this->detectCanonicalSource($real)) {
            return false;
        }

        // Upstream repository declared in manifest must match authoritative canonical repository identity
        if ($expectedUpstreamRepo === null || $expectedUpstreamRepo === '') {
            return false;
        }
        $normalizedExpected = $this->normalizeGitUrl($expectedUpstreamRepo);
        if (!in_array($normalizedExpected, self::CANONICAL_REPOSITORY_IDENTITIES, true)) {
            return false;
        }

        // Verify Git repository identity via local git config
        $cmd = sprintf('git --no-replace-objects -C %s config --get-regexp %s 2>/dev/null', escapeshellarg($real), escapeshellarg('^remote\..*\.url$'));
        exec($cmd, $outUrls, $retUrls);

        $hasMatchingRemote = false;
        foreach ($outUrls as $line) {
            $parts = explode(' ', trim($line), 2);
            if (count($parts) === 2) {
                $url = trim($parts[1]);
                $normalizedUrl = $this->normalizeGitUrl($url);
                if (in_array($normalizedUrl, self::CANONICAL_REPOSITORY_IDENTITIES, true)) {
                    $hasMatchingRemote = true;
                    break;
                }
            }
        }

        return $hasMatchingRemote;
    }

    private function verifyExactSourceCommit(string $sourceRoot, string $commit): bool
    {
        $command = sprintf('git --no-replace-objects -C %s cat-file -t %s 2>/dev/null', escapeshellarg($sourceRoot), escapeshellarg($commit));
        $output = [];
        exec($command, $output, $exitCode);
        $objectType = trim(implode('', $output));
        if ($exitCode === 0 && $objectType === 'commit') {
            return true;
        }

        $error = $exitCode === 0
            ? "invalid-authoritative-source-type: {$commit} is '{$objectType}', expected 'commit'"
            : "authoritative-commit-not-found: commit {$commit} not found in canonical source repository";
        if (!in_array($error, $this->errors, true)) {
            $this->errors[] = $error;
        }
        return false;
    }

    private function normalizeGitUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        // Query and fragment are strictly forbidden on Git repository URLs
        if (str_contains($url, '?') || str_contains($url, '#')) {
            return null;
        }

        if (str_contains($url, '://')) {
            $parsed = parse_url($url);
            if ($parsed === false || !isset($parsed['scheme']) || !isset($parsed['host']) || !isset($parsed['path'])) {
                return null;
            }

            if (isset($parsed['query']) || isset($parsed['fragment'])) {
                return null;
            }

            $scheme = strtolower($parsed['scheme']);
            $port = $parsed['port'] ?? null;

            if ($scheme === 'https') {
                if ($port !== null && $port !== 443) {
                    return null;
                }
            } elseif ($scheme === 'ssh') {
                if ($port !== null && $port !== 22) {
                    return null;
                }
            } else {
                return null;
            }

            $host = strtolower($parsed['host']);
            $rawPath = $parsed['path'];

            if (!preg_match('#^/([a-zA-Z0-9_.-]+)/([a-zA-Z0-9_.-]+)(/?)$#', $rawPath, $m)) {
                return null;
            }
        } elseif (preg_match('/^(?:[a-zA-Z0-9_.-]+@)?([a-zA-Z0-9_.-]+):(.+)$/', $url, $matchScp)) {
            $host = strtolower($matchScp[1]);
            $rawPath = $matchScp[2];

            if (!preg_match('#^([a-zA-Z0-9_.-]+)/([a-zA-Z0-9_.-]+)(/?)$#', $rawPath, $m)) {
                return null;
            }
        } else {
            return null;
        }

        $owner = strtolower($m[1]);
        $repo = strtolower($m[2]);

        if ($owner === '.' || $owner === '..' || $repo === '.' || $repo === '..' || $repo === '.git') {
            return null;
        }

        if (str_ends_with($repo, '.git')) {
            $repo = substr($repo, 0, -4);
        }

        if ($host === '' || $owner === '' || $repo === '' || $repo === '.' || $repo === '..') {
            return null;
        }

        return "{$host}/{$owner}/{$repo}";
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectCanonicalSource(): array
    {
        $governanceSurfaces = [];
        $knownSurfaces = [
            'AGENTS.md',
            'standards/STANDARDS_ADOPTION_STANDARD_AR.md',
            'standards/ai/AI_COLLABORATION_WORKFLOW_AR.md',
            'standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md',
            'standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md',
            'standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md',
            'standards/governance/STANDARD_VERSIONING_POLICY_AR.md',
            'docs/decisions/DECISIONS_INDEX.md',
        ];

        foreach ($knownSurfaces as $surface) {
            if (is_file($this->rootDir . '/' . $surface)) {
                $governanceSurfaces[] = $surface;
            }
        }
        sort($governanceSurfaces);

        $indexFull = $this->rootDir . '/docs/decisions/DECISIONS_INDEX.md';
        if (!is_file($indexFull)) {
            $this->errors[] = 'missing-required-decision-index: canonical source requires docs/decisions/DECISIONS_INDEX.md';
            $decisionIndexRel = null;
            $activeDecisions = [];
        } else {
            $decisionIndexRel = 'docs/decisions/DECISIONS_INDEX.md';
            $activeDecisions = $this->parseAndValidateDecisionIndex($indexFull);
        }

        return [
            'adoption_commit' => null,
            'decision_index' => $decisionIndexRel,
            'explicit_exceptions_overrides' => [],
            'governance_surfaces' => $governanceSurfaces,
            'indexed_active_decisions' => $activeDecisions,
            'operational_assets' => null,
            'overall_resolution_status' => null,
            'profile_activations' => [],
            'resolved_applicable_standards' => [],
            'upstream_repository' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectSelectiveAdoption(string $manifestRelPath): array
    {
        $manifestFull = $this->rootDir . '/' . $manifestRelPath;
        $content = (string) file_get_contents($manifestFull);
        $visible = $this->visibleMarkdownText($content);
        $localStandardsRoot = dirname($manifestRelPath);

        // 1. Upstream repository
        $upstreamRepo = $this->extractUpstreamRepository($visible);
        if ($upstreamRepo === null || $upstreamRepo === '') {
            $this->errors[] = 'malformed-manifest: missing Upstream Repository';
        }

        // 2. Adoption commit
        $adoptionCommit = $this->extractAdoptionCommit($visible);
        if ($adoptionCommit === null || !preg_match('/^[0-9a-fA-F]{40}$/', $adoptionCommit)) {
            $this->errors[] = 'malformed-manifest: invalid or missing Adoption Commit';
        }

        // 3. Overall Resolution Status
        $resolutionStatus = $this->extractOverallResolutionStatus($visible);
        if ($resolutionStatus === null || $resolutionStatus === '') {
            $this->errors[] = 'missing-overall-resolution-status';
        } elseif ($resolutionStatus !== 'VALID') {
            $this->errors[] = "incomplete-or-invalid-adoption: Overall Resolution Status is not VALID ('{$resolutionStatus}')";
        }

        // 4. Active Profiles
        $profileActivations = $this->extractProfileActivations($visible);

        // 5. Resolved Applicable Standards
        $controlAdoption = $this->recordedControlAdoption($content, $manifestRelPath);
        $resolvedStandards = $this->extractAndVerifyResolvedStandards($content, $manifestRelPath, $profileActivations);

        // 7. Explicit Exceptions / Overrides
        $exceptions = $this->extractExceptionsOverrides($visible);

        // Manifest Validation source checkout verification (if in manifest-validation mode)
        $canonicalSourceVerified = false;
        if ($this->validationMode === 'manifest-validation') {
            if ($this->sourceRootDir === null || $this->sourceRootDir === '') {
                if (!in_array('manifest-validation-source-root-missing: --source-root is required in manifest-validation mode', $this->errors, true)) {
                    $this->errors[] = 'manifest-validation-source-root-missing: --source-root is required in manifest-validation mode';
                }
            } else {
                $normalizedManifestUpstream = $upstreamRepo !== null ? $this->normalizeGitUrl($upstreamRepo) : null;
                if (!in_array($normalizedManifestUpstream, self::CANONICAL_REPOSITORY_IDENTITIES, true)) {
                    $this->errors[] = "invalid-manifest-upstream-repository: manifest Upstream Repository ('{$upstreamRepo}') does not match canonical standards repository identity";
                }
                if (!$this->verifyCanonicalSourceRepository($this->sourceRootDir, $upstreamRepo)) {
                    $this->errors[] = "invalid-canonical-source-repository: cannot verify canonical standards repository identity at {$this->sourceRootDir}";
                } else {
                    $canonicalSourceVerified = true;
                    if ($adoptionCommit !== null && preg_match('/^[0-9a-fA-F]{40}$/', $adoptionCommit)) {
                        $this->verifyExactSourceCommit($this->sourceRootDir, $adoptionCommit);
                    }
                }
            }
        }

        // 6. Operational Assets
        $operationalAssets = $this->extractAndVerifyOperationalAssets(
            $content,
            $adoptionCommit,
            $exceptions,
            $canonicalSourceVerified,
        );

        if ($operationalAssets !== null) {
            $this->verifyPinnedSkillProcedures($operationalAssets, $resolvedStandards, $controlAdoption, $manifestRelPath);
        }

        // 8. Governance Surfaces in consumer
        $surfaces = [$manifestRelPath];
        if (is_file($this->rootDir . '/AGENTS.md')) {
            $surfaces[] = 'AGENTS.md';
        }
        $localAdoptionStd = $localStandardsRoot . '/standards/STANDARDS_ADOPTION_STANDARD_AR.md';
        if (is_file($this->rootDir . '/' . $localAdoptionStd)) {
            $surfaces[] = $localAdoptionStd;
        }
        $localDecisionIndex = 'docs/decisions/DECISIONS_INDEX.md';
        $hasLocalDecisionIndex = is_file($this->rootDir . '/' . $localDecisionIndex);
        if ($hasLocalDecisionIndex) {
            $surfaces[] = $localDecisionIndex;
        }
        sort($surfaces);

        // 9. Decision Index verification
        $decisionGovernanceRequired = $this->isDecisionGovernanceApplicable($resolvedStandards);
        $decisionIndexRel = null;
        $activeDecisions = [];

        if ($decisionGovernanceRequired && !$hasLocalDecisionIndex) {
            $this->errors[] = 'missing-required-decision-index: std-decision-governance is applicable';
        } elseif ($hasLocalDecisionIndex) {
            $decisionIndexRel = $localDecisionIndex;
            $activeDecisions = $this->parseAndValidateDecisionIndex($this->rootDir . '/' . $localDecisionIndex);
        }

        return [
            'adoption_commit' => $adoptionCommit,
            'decision_index' => $decisionIndexRel,
            'explicit_exceptions_overrides' => array_column($exceptions, 'display_line'),
            'governance_surfaces' => $surfaces,
            'indexed_active_decisions' => $activeDecisions,
            'operational_assets' => $operationalAssets,
            'overall_resolution_status' => $resolutionStatus,
            'profile_activations' => $profileActivations,
            'resolved_applicable_standards' => $resolvedStandards,
            'upstream_repository' => $upstreamRepo,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEmptyData(): array
    {
        return [
            'adoption_commit' => null,
            'decision_index' => null,
            'explicit_exceptions_overrides' => [],
            'governance_surfaces' => [],
            'indexed_active_decisions' => [],
            'operational_assets' => null,
            'overall_resolution_status' => null,
            'profile_activations' => [],
            'resolved_applicable_standards' => [],
            'upstream_repository' => null,
        ];
    }

    private function extractUpstreamRepository(string $content): ?string
    {
        // Match embedded URLs and SCP remotes without treating ordinary paths or prose labels as remotes.
        $embeddedRepository = <<<'REGEX'
~(?<![\w@./:+-])
(?: [a-z][a-z0-9+.-]*://
  | (?: [a-z0-9_.-]+@[a-z0-9_.-]+ | [a-z0-9-]+\.[a-z0-9_.-]+ | [a-z0-9_-]+(?=:[^\s`<>()\[\]{}"';,]*/) ):
)
[^\s`<>()\[\]{}"';,]+?
(?= [\s`<>()\[\]{}"';,] | [.!]+(?=[\s<>()\[\]{}"';,]|$) | $ )~ix
REGEX;
        $wholeRepository = <<<'REGEX'
~^(?:[a-z][a-z0-9+.-]*://|(?:[^@\s`<>()\[\]{}"';,]+@)?[^:/\s`<>()\[\]{}"';,]+[/:])[^\s`<>()\[\]{}"';,]+$~iD
REGEX;
        $repositories = $this->extractSourceFieldValues(
            $content,
            'Upstream Repository',
            $wholeRepository,
            $embeddedRepository
        );
        $identities = [];
        foreach ($repositories as $repository) {
            $identity = $this->normalizeGitUrl($repository);
            $identities[] = in_array($identity, self::CANONICAL_REPOSITORY_IDENTITIES, true)
                ? self::CANONICAL_REPOSITORY_IDENTITIES[0] : ($identity ?? $repository);
        }
        if (count(array_unique($identities)) > 1) {
            $this->errors[] = 'ambiguous-manifest-upstream-repository: conflicting recorded repository identities';
            return null;
        }
        return $repositories[0] ?? null;
    }

    private function extractAdoptionCommit(string $content): ?string
    {
        $commits = [];
        foreach ($this->extractSourceFieldValues($content, 'Adoption Commit', '/^[0-9a-fA-F]{40}$/D', '/\b[0-9a-fA-F]{40}\b/') as $value) {
            if (preg_match('/^[0-9a-fA-F]{40}$/D', $value) !== 1) {
                return null;
            }
            $commits[strtolower($value)] = $value;
        }
        if (count($commits) > 1) {
            $this->errors[] = 'ambiguous-adoption-commit: conflicting recorded source commits';
            return null;
        }

        return reset($commits) ?: null;
    }

    private function extractOverallResolutionStatus(string $content): ?string
    {
        // Keep historical list items whose field name and value are separated only by whitespace.
        preg_match_all('/^[ \t]*-[ \t]*Overall Resolution Status[ \t]+([^:\r\n][^\r\n]*)$/im', $content, $legacy);
        $status = '(?:VALID|INVALID|OWNER DECISION REQUIRED)';
        $statuses = array_unique($this->extractSourceFieldValues(
            $content,
            'Overall Resolution Status',
            '/^' . $status . '$/D',
            '/\b' . $status . '\b/',
            $legacy[1]
        ));
        if (count($statuses) > 1) {
            $this->errors[] = 'ambiguous-overall-resolution-status: conflicting recorded statuses';
            return null;
        }
        return reset($statuses) ?: null;
    }

    /**
     * @param list<string> $legacyValues
     * @return list<string>
     */
    private function extractSourceFieldValues(
        string $content,
        string $name,
        string $valuePattern,
        string $tokenPattern,
        array $legacyValues = []
    ): array {
        $values = [];
        foreach ($this->manifestSections($content, '/^' . preg_quote($name, '/') . '$/i', includeFenced: false) as $section) {
            foreach (explode("\n", $section) as $line) {
                // The historical Upstream heading also contains top-level adoption fields.
                if (preg_match('/^[ \t]*(?:[-*+][ \t]+)?(?:\*\*)?(?:Upstream Repository|Adoption Commit|Adoption Date|Overall Resolution Status)(?::|\*\*)/i', $line) === 1) {
                    continue;
                }
                $tokens = self::sourceFieldTokens($line, $valuePattern, $tokenPattern);
                if ($tokens !== []) {
                    array_push($values, ...$tokens);
                } elseif (preg_match('/^\S+$/D', trim($line)) === 1
                    || (self::isManifestInventoryRow($line) && !self::isManifestProseListItem($line))
                ) {
                    $this->rejectManifestInventoryRow($name, $line);
                }
            }
        }
        foreach (array_merge($this->extractHeaderValues($content, $name), $legacyValues) as $fieldValue) {
            $tokens = self::sourceFieldTokens($fieldValue, $valuePattern, $tokenPattern);
            array_push($values, ...($tokens !== [] ? $tokens : [self::unwrapFieldValue($fieldValue)]));
        }
        return $values;
    }

    /** @return list<string> */
    private static function sourceFieldTokens(string $line, string $valuePattern, string $tokenPattern): array
    {
        preg_match_all($tokenPattern, $line, $matches);
        $value = self::unwrapFieldValue($line);
        if (count($matches[0]) <= 1 && preg_match($valuePattern, $value) === 1) {
            return [$value];
        }
        return $matches[0];
    }

    /** @return list<string> */
    private function extractHeaderValues(string $content, string $name): array
    {
        $pattern = '/^[ \t]*(?:[-*+][ \t]+)?(?:\*\*)?' . preg_quote($name, '/') . '(?::\*\*|\*\*:|\*\*|:)[ \t]*([^\r\n]*)$/im';
        preg_match_all($pattern, $content, $fields);
        return array_map([self::class, 'unwrapFieldValue'], $fields[1]);
    }

    private static function unwrapFieldValue(string $raw): string
    {
        $value = trim($raw);
        return preg_match('/^`([^`]*)`$/D', $value, $match) === 1 ? trim($match[1]) : $value;
    }

    /**
     * @return list<array{profile_id: string, scope: string, version: string}>
     */
    private function extractProfileActivations(string $content): array
    {
        $activations = [];

        foreach ($this->manifestSections($content, '/^(?:Active Profiles|Profile Activations)$/i', includeFenced: false, includeSubheadings: true) as $section) {
            foreach (preg_split('/(?=^ {0,3}#{3,6}[ \t]+)/m', $section) ?: [] as $block) {
                if (preg_match('/\A {0,3}#{3,6}[ \t]+Activation[ \t]+\d+:[ \t]+(\x60?)([a-z0-9_-]+)\1(?:[ \t]+#+)?[ \t]*$/im', $block, $heading) === 1) {
                    $activations[] = $this->readProfileActivation($heading[2], substr($block, strlen($heading[0])));
                } else {
                    if (preg_match('/\A {0,3}#{3,6}[ \t]+Activation\b[^\r\n]*/i', $block, $heading)) {
                        $this->rejectManifestInventoryRow('Active Profiles', $heading[0]);
                    }
                    array_push($activations, ...$this->readProfileInventoryRows($block));
                }
            }
        }

        $recorded = [];
        foreach ($activations as $activation) {
            $profile = $activation['profile_id'];
            $scope = $activation['scope'];
            $key = $profile . "\0" . $scope;
            if (!isset($recorded[$key])) {
                $recorded[$key] = $activation;
                continue;
            }
            foreach ($activation['fields'] as $field => $value) {
                if (isset($recorded[$key]['fields'][$field]) && $recorded[$key]['fields'][$field] !== $value) {
                    $fieldLabel = $field === 'Profile Version' ? '' : ", {$field}";
                    $this->errors[] = "conflicting-manifest-section: Active Profiles ({$profile} at {$scope}{$fieldLabel})";
                }
            }
            $recorded[$key]['fields'] += $activation['fields'];
            $recorded[$key]['requires_status'] = $recorded[$key]['requires_status'] || $activation['requires_status'];
        }
        $activations = [];
        foreach ($recorded as $activation) {
            $profile = $activation['profile_id'];
            $fields = $activation['fields'];
            if ($activation['requires_status'] && ($fields['Resolution Status'] ?? '') === '') {
                $this->errors[] = "missing-profile-activation-status: {$profile}";
            }
            $activations[] = ['profile_id' => $profile, 'scope' => $activation['scope'], 'version' => $fields['Profile Version'] ?? ''];
        }
        usort($activations, static fn(array $a, array $b): int => strcmp($a['profile_id'] . $a['scope'], $b['profile_id'] . $b['scope']));
        return $activations;
    }

    /** @return array{profile_id: string, scope: string, fields: array<string, string>, requires_status: bool} */
    private function readProfileActivation(string $profile, string $block): array
    {
        $fields = ['Profile Version', 'Scope', 'Resolution Status', 'Exception State'];
        foreach (explode("\n", $block) as $line) {
            if (self::isManifestInventoryRow($line) && !self::isManifestProseListItem($line)
                && preg_match('/^[ \t]*(?:[-*+][ \t]+)?(?:\*\*)?(?:Profile Version|Scope|Resolution Status|Exception State)(?::|\*\*)/i', $line) !== 1
            ) {
                $this->rejectManifestInventoryRow('Active Profiles', $line);
            }
        }
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = array_values(array_unique($this->extractHeaderValues($block, $field)));
        }
        $scope = $values['Scope'][0] ?? '/';
        $status = $values['Resolution Status'][0] ?? '';
        if (count($values['Resolution Status']) > 1) {
            $this->errors[] = "ambiguous-profile-activation-status: {$profile}";
        } elseif ($status !== '' && $status !== 'VALID') {
            $this->errors[] = "invalid-profile-activation-status: {$profile} status is '{$status}'";
        }
        foreach (['Profile Version', 'Scope', 'Exception State'] as $field) {
            if (count($values[$field]) > 1) {
                $this->errors[] = "conflicting-manifest-section: Active Profiles ({$profile} at {$scope}, {$field})";
            }
        }
        unset($values['Scope']);
        $explicit = [];
        foreach ($values as $field => $recordedValues) {
            if ($recordedValues !== []) {
                $explicit[$field] = $recordedValues[0];
            }
        }
        return ['profile_id' => $profile, 'scope' => $scope, 'fields' => $explicit, 'requires_status' => true];
    }

    /** @return list<array{profile_id: string, scope: string, fields: array<string, string>, requires_status: bool}> */
    private function readProfileInventoryRows(string $block): array
    {
        $records = [];
        foreach (explode("\n", $block) as $line) {
            $line = trim($line);
            if (!self::isManifestInventoryRow($line) || self::isEmptyInventoryMarker($line)) {
                continue;
            }
            // Older inventories recorded a profile name without scope or version information.
            if (preg_match('/^[-*+][ \t]+(\x60?)[a-z0-9_-]+\1$/iD', $line)) {
                continue;
            }
            if (preg_match('/^[-*+][ \t]+\x60?([a-z0-9_-]+)\x60?[ \t]*(?:\(v?([0-9.]+)\))?[ \t]*(?:@|scope:)[ \t]*(.+)$/iD', $line, $bullet)) {
                $fields = $bullet[2] === '' ? [] : ['Profile Version' => $bullet[2]];
                $records[] = ['profile_id' => $bullet[1], 'scope' => self::unwrapFieldValue($bullet[3]), 'fields' => $fields, 'requires_status' => false];
                continue;
            }
            $table = $this->parsePipeTableRow($line);
            if ($table !== null && count($table) === 3) {
                [$profile, $version, $scope] = array_map([self::class, 'unwrapFieldValue'], $table);
                if ((strtolower($profile) === 'profile id' && in_array(strtolower($version), ['version', 'profile version'], true)
                        && strtolower($scope) === 'scope')
                    || count(preg_grep('/^:?-{3,}:?$/D', $table)) === 3
                ) {
                    continue;
                }
                if (preg_match('/^[a-z0-9_-]+$/iD', $profile) && preg_match('/^v?([0-9.]+)$/D', $version, $value) && $scope !== '') {
                    $records[] = ['profile_id' => $profile, 'scope' => $scope, 'fields' => ['Profile Version' => $value[1]], 'requires_status' => false];
                    continue;
                }
            }
            if (!self::isManifestProseListItem($line)) {
                $this->rejectManifestInventoryRow('Active Profiles', $line);
            }
        }
        return $records;
    }

    /**
     * @param list<array{profile_id: string, scope: string, version: string}> $profileActivations
     * @return list<array{local_path: string, recorded_version: string, standard_id: ?string}>
     */
    private function extractAndVerifyResolvedStandards(string $content, string $manifestRelPath, array $profileActivations): array
    {
        $sets = [];
        $attributions = [];
        foreach ($this->manifestSections($content, '/^(?:Final Resolved |Resolved |Pinned )?Applicable Standards(?: Set)?$/i') as $section) {
            $inventories = $this->manifestTextInventories($section);
            foreach ($inventories as $inventory) {
                $sets[] = $this->extractFencedResolvedStandards($inventory, $manifestRelPath);
            }
            $visible = [];
            $hasAttributions = false;
            foreach (explode("\n", $this->visibleMarkdownText($section)) as $line) {
                $attribution = $this->parseFinalSetAttribution(trim($line));
                if ($attribution !== null) {
                    $attributions[] = $attribution;
                    $hasAttributions = true;
                } elseif (!self::isManifestProseListItem($line)) {
                    $visible[] = $line;
                }
            }
            if (($inventories === [] && !$hasAttributions) || array_filter($visible, [self::class, 'isManifestInventoryRow']) !== []) {
                $sets[] = $this->extractVisibleResolvedStandards($visible, $manifestRelPath);
            }
        }

        $standards = $this->consistentManifestInventory($sets, 'ambiguous-resolved-standards-inventory: conflicting recorded Final Sets');
        if ($standards !== null || $sets === []) {
            $this->verifyFinalSetAttributions($attributions, $profileActivations, $standards ?? []);
        }
        return $standards ?? [];
    }

    /**
     * Historical visible list syntax: prose without inventory references, then
     * `profile` (`X.Y.Z`): `path.md` (`X.Y.Z`), ... with an optional final period.
     *
     * @return array{profile: string, version: string, items: list<array{path: string, version: string}>}|null
     */
    private function parseFinalSetAttribution(string $line): ?array
    {
        $version = '[0-9]+\.[0-9]+\.[0-9]+';
        $path = '[^`\r\n]+\.md';
        $item = '`' . $path . '` \(`' . $version . '`\)';
        if (!preg_match('~^[-*+][ \t]+(?<prefix>.*?\S)[ \t]+`(?<profile>[a-zA-Z0-9_-]+)` \(`(?<version>' . $version . ')`\): '
                . '(?<items>' . $item . '(?:, ' . $item . ')*)\.?$~D', $line, $row)
            || self::hasManifestInventoryReference($row['prefix'])
            || preg_match('~' . self::MARKDOWN_LINK . '~', $row['items']) === 1
        ) {
            return null;
        }

        preg_match_all('~`(' . $path . ')` \(`(' . $version . ')`\)~', $row['items'], $items, PREG_SET_ORDER);
        return ['profile' => $row['profile'], 'version' => $row['version'], 'items' => array_map(
            static fn(array $item): array => ['path' => $item[1], 'version' => $item[2]],
            $items
        )];
    }

    /**
     * Match against recorded activations and one Final Set path per item, at a path
     * segment boundary. Each row states a subset and repeated rows must agree.
     *
     * @param list<array{profile: string, version: string, items: list<array{path: string, version: string}>}> $attributions
     * @param list<array{profile_id: string, scope: string, version: string}> $activations
     * @param list<array{local_path: string, recorded_version: string, standard_id: ?string}> $standards
     */
    private function verifyFinalSetAttributions(array $attributions, array $activations, array $standards): void
    {
        $activeVersions = [];
        foreach ($activations as $activation) {
            $activeVersions[$activation['profile_id']][$activation['version']] = true;
        }
        $recorded = [];
        foreach ($attributions as ['profile' => $profile, 'version' => $version, 'items' => $items]) {
            if (!isset($activeVersions[$profile][$version])) {
                $this->errors[] = "final-set-attribution-unknown-activation: {$profile} {$version}";
                continue;
            }
            $members = [];
            foreach ($items as ['path' => $path, 'version' => $recordedVersion]) {
                $matches = array_filter($standards, static fn(array $standard): bool => $standard['local_path'] === $path
                    || str_ends_with($standard['local_path'], '/' . $path));
                if ($matches === []) {
                    $this->errors[] = "final-set-attribution-unresolved-path: {$profile}: {$path}";
                    continue;
                }
                if (count($matches) > 1) {
                    $this->errors[] = "final-set-attribution-ambiguous-path: {$profile}: {$path}";
                    continue;
                }
                $standard = reset($matches);
                $localPath = $standard['local_path'];
                $expectedVersion = $standard['recorded_version'];
                if ($recordedVersion !== $expectedVersion) {
                    $this->errors[] = "final-set-attribution-version-mismatch: {$profile}: {$localPath} expected {$expectedVersion}, recorded {$recordedVersion}";
                }
                $members[$localPath] = $recordedVersion;
            }
            ksort($members, SORT_STRING);
            $row = [$version, $members];
            if (isset($recorded[$profile]) && $recorded[$profile] !== $row) {
                $this->errors[] = "conflicting-final-set-attribution: {$profile}";
            }
            $recorded[$profile] ??= $row;
        }
    }

    /** @return list<array{local_path: string, recorded_version: string, standard_id: ?string}> */
    private function extractFencedResolvedStandards(string $inventory, string $manifestRelPath): array
    {
        $standards = [];
        foreach (explode("\n", $inventory) as $line) {
            $line = trim($line);
            if ($line === '' || self::isEmptyInventoryMarker($line)) {
                continue;
            }
            if (!preg_match('/^([a-zA-Z0-9_\-.\/]+\.md)\s+version\s+([0-9]+\.[0-9]+\.[0-9]+)$/i', $line, $matches)) {
                $this->errors[] = 'malformed-resolved-standard-row: cannot parse fenced entry';
                continue;
            }
            $standards[] = $this->verifySingleResolvedStandard($matches[1], $matches[2], $manifestRelPath);
        }
        return $this->sortResolvedStandards($standards);
    }

    /**
     * @param list<string> $lines
     * @return list<array{local_path: string, recorded_version: string, standard_id: ?string}>
     */
    private function extractVisibleResolvedStandards(array $lines, string $manifestRelPath): array
    {
        $hasTableRows = false;
        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '|')) {
                $hasTableRows = true;
                break;
            }
        }

        if ($hasTableRows) {
            return $this->extractResolvedStandardsTable($lines, $manifestRelPath);
        }

        $standards = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (!self::isManifestInventoryRow($line) || self::isEmptyInventoryMarker($line)) {
                continue;
            }

            $row = $this->parseResolvedStandardListRow($line);
            if ($row !== null) {
                [$path, $version, $relativeLink] = $row;
                $standards[] = $this->verifySingleResolvedStandard($path, $version, $manifestRelPath, $relativeLink);
                continue;
            }
            $this->errors[] = 'malformed-resolved-standard-row: cannot parse declared list entry';
        }

        return $this->sortResolvedStandards($standards);
    }

    /** @return array{string, ?string, bool}|null */
    private function parseResolvedStandardListRow(string $line): ?array
    {
        if (preg_match('/^[-*+][ \t]+\[[^\]]+\]\(([^()]*)\)[ \t]+\((?:version:?[ \t]*)?v?([0-9]+\.[0-9]+\.[0-9]+)\)$/i', $line, $matches)) {
            return [$matches[1], $matches[2], true];
        }
        if (preg_match('/^[-*+][ \t]+`?([a-zA-Z0-9_\-.\/]+\.md)`?(?:[ \t]*\([ \t]*(?:version:?[ \t]*)?v?([0-9]+\.[0-9]+\.[0-9]+)[ \t]*\)|[ \t]+v?([0-9]+\.[0-9]+\.[0-9]+))?$/i', $line, $matches)) {
            $version = ($matches[2] ?? '') ?: ($matches[3] ?? null);
            return [$matches[1], $version, false];
        }
        return null;
    }

    /**
     * @param list<string> $lines
     * @return list<array{local_path: string, recorded_version: string, standard_id: ?string}>
     */
    private function extractResolvedStandardsTable(array $lines, string $manifestRelPath): array
    {
        $rows = [];
        $preamble = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '|')) {
                $rows[] = $line;
                continue;
            }
            if ($rows === []) {
                $preamble[] = $line;
                continue;
            }
            $rows[] = $line;
        }

        foreach ($preamble as $line) {
            if (self::isManifestInventoryRow($line) || str_contains($line, '.md') || str_contains($line, '](')) {
                $this->errors[] = 'malformed-resolved-standards-table: declared Standard row appears before table header';
                return [];
            }
        }
        if (count($rows) < 2 || !str_starts_with($rows[0], '|')) {
            $this->errors[] = 'malformed-resolved-standards-table: missing header or separator';
            return [];
        }

        $header = $this->parsePipeTableRow($rows[0]);
        if ($header === null || !in_array(count($header), [2, 4], true)) {
            $this->errors[] = 'malformed-resolved-standards-table: unsupported header column count';
            return [];
        }
        $normalizedHeaders = array_map(static fn(string $cell): string => strtolower(trim($cell, "`* \t")), $header);
        $standardColumn = null;
        $versionColumn = null;
        $standardIdColumn = null;
        $provenanceColumn = null;
        foreach ($normalizedHeaders as $index => $label) {
            if (in_array($label, ['standard', 'standard path', 'standard file', 'standard reference', 'applicable standard', 'resolved applicable standard'], true)) {
                if ($standardColumn !== null || $standardIdColumn !== null) {
                    $standardColumn = -1;
                    break;
                }
                $standardColumn = $index;
            }
            if ($label === 'local path') {
                if ($standardColumn !== null) {
                    $standardColumn = -1;
                    break;
                }
                $standardColumn = $index;
            }
            if (in_array($label, ['version', 'standard version'], true)) {
                if ($versionColumn !== null) {
                    $versionColumn = -1;
                    break;
                }
                $versionColumn = $index;
            }
            if ($label === 'standard id') {
                if ($standardIdColumn !== null) {
                    $standardIdColumn = -1;
                    break;
                }
                $standardIdColumn = $index;
            }
            if ($label === 'resolution provenance') {
                if ($provenanceColumn !== null) {
                    $provenanceColumn = -1;
                    break;
                }
                $provenanceColumn = $index;
            }
        }
        $isTwoColumnSchema = count($header) === 2
            && $standardColumn !== null && $standardColumn >= 0
            && $standardIdColumn === null && $provenanceColumn === null;
        $isFourColumnSchema = count($header) === 4
            && $standardColumn !== null && $standardColumn >= 0
            && $standardIdColumn !== null && $standardIdColumn >= 0
            && $provenanceColumn !== null && $provenanceColumn >= 0;
        if ((!$isTwoColumnSchema && !$isFourColumnSchema)
            || $versionColumn === null || $versionColumn < 0
            || count(array_unique(array_filter([$standardColumn, $versionColumn, $standardIdColumn, $provenanceColumn], static fn($column): bool => $column !== null))) !== count(array_filter([$standardColumn, $versionColumn, $standardIdColumn, $provenanceColumn], static fn($column): bool => $column !== null))) {
            $this->errors[] = 'malformed-resolved-standards-table: header must identify the supported Standard/Version schema';
            return [];
        }

        $separator = $this->parsePipeTableRow($rows[1]);
        if ($separator === null || count($separator) !== count($header)) {
            $this->errors[] = 'malformed-resolved-standards-table: missing or malformed separator';
            return [];
        }
        foreach ($separator as $cell) {
            if (!preg_match('/^:?-{3,}:?$/', trim($cell))) {
                $this->errors[] = 'malformed-resolved-standards-table: missing or malformed separator';
                return [];
            }
        }

        $standards = [];
        $seenTargets = [];
        foreach (array_slice($rows, 2) as $row) {
            $cells = $this->parsePipeTableRow($row);
            if ($cells === null || count($cells) !== count($header)) {
                $this->errors[] = 'malformed-resolved-standard-row: inconsistent table column count';
                continue;
            }

            $standardCell = trim($cells[$standardColumn]);
            $versionCell = trim($cells[$versionColumn]);
            $recordedStandardId = $standardIdColumn !== null ? trim($cells[$standardIdColumn], "` \t") : null;
            foreach ($cells as $cellIndex => $cell) {
                if ($cellIndex !== $standardColumn && preg_match('/\[[^\]]*\]\([^)]*\)/', $cell)) {
                    $this->errors[] = 'malformed-resolved-standard-row: Markdown link is outside the Standard path cell';
                    continue 2;
                }
            }
            if ($standardIdColumn !== null && !preg_match('/^std-[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) $recordedStandardId)) {
                $this->errors[] = 'malformed-resolved-standard-row: Standard ID cell is invalid';
                continue;
            }
            if ($provenanceColumn !== null && trim($cells[$provenanceColumn]) === '') {
                $this->errors[] = 'malformed-resolved-standard-row: Resolution provenance cell is empty';
                continue;
            }
            $linkCount = preg_match_all('/\[[^\]]*\]\([^)]*\)/', $standardCell);
            if ($linkCount > 1) {
                $this->errors[] = 'malformed-resolved-standard-row: multiple Standard links in one row';
                continue;
            }
            if ($standardIdColumn !== null && $linkCount !== 1) {
                $this->errors[] = 'malformed-resolved-standard-row: Local path cell must contain one Markdown link';
                continue;
            }
            if ($linkCount === 1) {
                if (!preg_match('/^\[([^\]]+)\]\(([^()]*)\)$/', $standardCell, $linkMatches)) {
                    $this->errors[] = 'malformed-resolved-standard-row: ambiguous Markdown link cell';
                    continue;
                }
                $path = $linkMatches[2];
                $relativeLink = true;
            } else {
                if (!preg_match('/^`?([a-zA-Z0-9_\-.\/]+\.md)`?$/', $standardCell, $pathMatches)) {
                    $this->errors[] = 'malformed-resolved-standard-row: Standard cell must contain one local path or Markdown link';
                    continue;
                }
                $path = $pathMatches[1];
                $relativeLink = false;
            }
            if (preg_match('/\[[^\]]*\]\([^)]*\)/', $versionCell) || !preg_match('/^`?([0-9]+\.[0-9]+\.[0-9]+)`?$/', $versionCell, $versionMatches)) {
                $this->errors[] = 'malformed-resolved-standard-row: Version cell must contain one MAJOR.MINOR.PATCH value';
                continue;
            }
            if (isset($seenTargets[$path])) {
                $this->errors[] = 'malformed-resolved-standard-row: duplicate Standard path';
                continue;
            }
            $seenTargets[$path] = true;
            $standards[] = $this->verifySingleResolvedStandard($path, $versionMatches[1], $manifestRelPath, $relativeLink, $recordedStandardId);
        }

        return $this->sortResolvedStandards($standards);
    }

    /** @return list<string>|null */
    private function parsePipeTableRow(string $line): ?array
    {
        if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
            return null;
        }
        $cells = explode('|', substr($line, 1, -1));
        if (count($cells) < 2) {
            return null;
        }
        return array_map('trim', $cells);
    }

    /** @param list<array{local_path: string, recorded_version: string, standard_id: ?string}> $standards */
    private function sortResolvedStandards(array $standards): array
    {
        usort($standards, static fn(array $a, array $b): int => strcmp($a['local_path'], $b['local_path']));
        return $standards;
    }

    /**
     * @return array{local_path: string, recorded_version: string, standard_id: ?string}
     */
    private function verifySingleResolvedStandard(string $extractedPath, ?string $extractedVersion, string $manifestRelPath, bool $relativeLink = false, ?string $recordedStandardId = null): array
    {
        $normalizedPath = $this->normalizeResolvedStandardPath($extractedPath, $manifestRelPath, $relativeLink);
        if ($normalizedPath === null) {
            $this->errors[] = "invalid-local-standard-path: {$extractedPath}";
            return [
                'local_path' => $extractedPath,
                'recorded_version' => (string) $extractedVersion,
                'standard_id' => null,
            ];
        }
        $extractedPath = $normalizedPath;
        $fullPath = $this->rootDir . '/' . $extractedPath;
        if (!is_file($fullPath)) {
            $this->errors[] = "missing-local-standard: {$extractedPath}";
            return [
                'local_path' => $extractedPath,
                'recorded_version' => (string) $extractedVersion,
                'standard_id' => null,
            ];
        }

        $stdContent = $this->currentStandardMetadataText((string) file_get_contents($fullPath));
        $idFieldCount = preg_match_all('/^\s*(?:[-*]\s*)?\*{0,2}Standard ID:\*{0,2}\s*(.*?)\s*$/im', $stdContent, $idFields);
        $localStdId = $idFieldCount === 1 ? trim($idFields[1][0], "` \t") : null;
        if ($localStdId === null || !preg_match('/^std-[a-z0-9]+(?:-[a-z0-9]+)*$/', $localStdId)) {
            $this->errors[] = "missing-or-invalid-standard-id: {$extractedPath}";
            $localStdId = null;
        } elseif ($recordedStandardId !== null && $recordedStandardId !== $localStdId) {
            $this->errors[] = "standard-id-mismatch: {$extractedPath} expected {$recordedStandardId} but found {$localStdId}";
        }

        $versionFieldCount = preg_match_all('/^\s*(?:[-*]\s*)?\*{0,2}Standard Version:\*{0,2}\s*(.*?)\s*$/im', $stdContent, $versionFields);
        $localStdVersion = $versionFieldCount === 1 ? trim($versionFields[1][0], "` \t") : null;
        if ($localStdVersion === null || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', $localStdVersion)) {
            $this->errors[] = "missing-or-invalid-standard-version: {$extractedPath}";
            $localStdVersion = null;
        }

        if ($extractedVersion !== null && $localStdVersion !== null && $extractedVersion !== $localStdVersion) {
            $this->errors[] = "standard-version-mismatch: {$extractedPath} expected {$extractedVersion} but found {$localStdVersion}";
        }

        return [
            'local_path' => $extractedPath,
            'recorded_version' => $extractedVersion ?? $localStdVersion ?? '',
            'standard_id' => $localStdId,
        ];
    }

    /**
     * Excludes comments, fenced examples and explicitly titled ATX version-history sections
     * from current identity checks. History ends at the next heading of the same
     * or higher level; headings inside fences cannot open or close that scope.
     * All other text remains subject to the strict missing/duplicate-field checks.
     */
    private function currentStandardMetadataText(string $content): string
    {
        $currentLines = [];
        $historyLevel = null;
        foreach ($this->markdownLines($content) as [$line, $fenced]) {
            if ($fenced) {
                continue;
            }
            if (preg_match('/^ {0,3}(#{1,6})(?:[ \t]+|$)(.*)$/', $line, $heading) === 1) {
                $level = strlen($heading[1]);
                if ($historyLevel !== null && $level <= $historyLevel) {
                    $historyLevel = null;
                }
                $title = trim((string) preg_replace('/[ \t]+#+[ \t]*$/', '', $heading[2]));
                if ($historyLevel === null
                    && preg_match('/^(?:[0-9]+(?:\.[0-9]+)*[.)]?[ \t]+)?(?:Version History|سجل تغييرات المعيار)$/iu', $title) === 1
                ) {
                    $historyLevel = $level;
                }
            }

            if ($historyLevel === null) {
                $currentLines[] = $line;
            }
        }

        return implode("\n", $currentLines);
    }

    /**
     * Resolve outer Markdown sections without treating examples or comments as records.
     * A visible section may itself use a fenced block for its inventory.
     */
    private function manifestSections(
        string $content,
        string $headingPattern,
        bool $includeFenced = true,
        bool $includeSubheadings = false,
    ): \Generator
    {
        $lines = [];
        $level = null;
        foreach ($this->markdownLines($content) as [$line, $fenced]) {
            if (!$fenced && preg_match('/^ {0,3}(#{1,6})[ \t]+(.*)$/', $line, $match)) {
                $headingLevel = strlen($match[1]);
                if ($level !== null && $includeSubheadings && $headingLevel > $level) {
                    $lines[] = $line;
                    continue;
                }
                if ($level !== null) {
                    yield implode("\n", $lines) . "\n";
                    $lines = [];
                }
                $title = trim((string) preg_replace('/[ \t]+#+[ \t]*$/', '', $match[2]));
                $level = $headingLevel >= 2 && preg_match($headingPattern, $title) === 1 ? $headingLevel : null;
            } elseif ($level !== null && ($includeFenced || !$fenced)) {
                $lines[] = $line;
            }
        }
        if ($level !== null) {
            yield implode("\n", $lines) . "\n";
        }
    }

    /**
     * @template T
     * @param list<list<T>> $sets
     * @return list<T>|null
     */
    private function consistentManifestInventory(array $sets, string $error): ?array
    {
        $first = null;
        foreach ($sets as $rows) {
            $set = array_values(array_unique($rows, SORT_REGULAR));
            if ($first !== null && $first !== $set) {
                $this->errors[] = $error;
                return null;
            }
            $first = $set;
        }
        return $first;
    }

    private function visibleMarkdownText(string $content): string
    {
        $lines = [];
        foreach ($this->markdownLines($content) as [$line, $fenced]) {
            if (!$fenced) {
                $lines[] = $line;
            }
        }
        return implode("\n", $lines);
    }

    private static function isManifestInventoryRow(string $line): bool
    {
        $line = trim($line);
        return self::isEmptyInventoryMarker($line)
            || preg_match('~^(?:[-*+](?:[ \t]+|$)|\||[^\s`|]+\.md(?:[ \t]|$)|' . self::INLINE_CODE_SPAN . '$)|\|$~iD', $line) === 1
            || (preg_match('~' . self::INLINE_CODE_SPAN . '(*SKIP)(*F)|(?<!\\\\)\|~', $line) === 1
                && self::hasManifestInventoryReference($line));
    }

    private static function isManifestProseListItem(string $line): bool
    {
        return preg_match('/^[-*+](?:[ \t]+|$)/', trim($line)) === 1
            && !self::isEmptyInventoryMarker($line)
            && !self::hasManifestInventoryReference($line);
    }

    private static function hasManifestInventoryReference(string $line): bool
    {
        if (preg_match('~\.md\b|' . self::MARKDOWN_LINK . '|(?<![0-9.])[0-9]+\.[0-9]+\.[0-9]+\b|\bstd-[a-z0-9-]+~i', $line) === 1) {
            return true;
        }
        preg_match_all('~' . self::INLINE_CODE_SPAN . '~', $line, $spans);
        return preg_grep('~/~', $spans[0]) !== [];
    }

    private static function isEmptyInventoryMarker(string $line): bool
    {
        return preg_match('/^(?:[-*+][ \t]+)?(?:`(?:None|Empty)`|None|Empty)$/iD', trim($line)) === 1;
    }

    private function rejectManifestInventoryRow(string $section, string $line): void
    {
        $this->errors[] = "malformed-manifest-inventory-row: {$section}: " . trim($line);
    }

    /** @return list<string> */
    private function manifestTextInventories(string $section): array
    {
        $inventories = [];
        $inventory = null;
        foreach ($this->markdownLines($section) as [$line, $fenced, $boundary]) {
            if ($boundary === 'open') {
                $inventory = preg_match('/^ {0,3}(?:`{3,}|~{3,})(?:text)?[ \t]*$/i', $line) === 1 ? [] : null;
            } elseif ($inventory !== null && $boundary === 'close') {
                $inventories[] = implode("\n", $inventory);
                $inventory = null;
            } elseif ($inventory !== null && $fenced) {
                $inventory[] = $line;
            }
        }
        if ($inventory !== null) {
            $inventories[] = implode("\n", $inventory);
        }
        return $inventories;
    }

    /** @return \Generator<int, array{string, bool, 'open'|'close'|null}> */
    private function markdownLines(string $content): \Generator
    {
        $fenceCharacter = null;
        $fenceLength = 0;
        $inHtmlComment = false;
        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $line) {
            if ($fenceCharacter !== null) {
                $closing = '/^ {0,3}' . preg_quote($fenceCharacter, '/') . '{' . $fenceLength . ',}[ \t]*$/';
                $isClosing = preg_match($closing, $line) === 1;
                yield [$line, true, $isClosing ? 'close' : null];
                if ($isClosing) {
                    $fenceCharacter = null;
                }
                continue;
            }
            if ($inHtmlComment || preg_match('/^ {0,3}<!--/', $line) === 1) {
                $inHtmlComment = !str_contains($line, '-->');
                continue;
            }
            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $fence) === 1
                && ($fence[1][0] !== '`' || !str_contains($fence[2], '`'))
            ) {
                $fenceCharacter = $fence[1][0];
                $fenceLength = strlen($fence[1]);
                yield [$line, true, 'open'];
                continue;
            }
            yield [$line, false, null];
        }
    }

    private function normalizeResolvedStandardPath(string $path, string $manifestRelPath, bool $relativeLink): ?string
    {
        if ($path === '' || str_contains($path, '?') || str_contains($path, '#') || str_contains($path, '\\') || str_contains($path, "\0") || str_starts_with($path, '/') || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $path)) {
            return null;
        }

        $base = $relativeLink ? dirname($manifestRelPath) : '';
        $parts = $base === '.' || $base === '' ? [] : explode('/', $base);
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $normalized = implode('/', $parts);
        if (!str_ends_with(strtolower($normalized), '.md')) {
            return null;
        }

        $fullPath = $this->rootDir . '/' . $normalized;
        $realRoot = realpath($this->rootDir);
        $realFile = realpath($fullPath);
        if ($realFile !== false && ($realRoot === false || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR))) {
            return null;
        }
        if ($realRoot === false || $realFile === false || !is_file($realFile)) {
            return $normalized;
        }
        return str_replace(DIRECTORY_SEPARATOR, '/', substr($realFile, strlen($realRoot) + 1));
    }

    /**
     * @param list<array{local_path: string, recorded_version: string, standard_id: ?string}> $resolvedStandards
     */
    private function isDecisionGovernanceApplicable(array $resolvedStandards): bool
    {
        foreach ($resolvedStandards as $std) {
            if ($std['standard_id'] === 'std-decision-governance') {
                return true;
            }
            if (str_ends_with($std['local_path'], 'DECISION_GOVERNANCE_STANDARD_AR.md')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return list<array{canonical_contract_owner: string, decision_id: string, decision_record: string, record_exists: bool, scope_concern: string, status: string, title: string}>
     */
    private function parseAndValidateDecisionIndex(string $indexFile): array
    {
        $content = file_get_contents($indexFile);
        $activeDecisions = [];
        $seenIds = [];
        $recognizedStatuses = ['PROPOSED', 'ACTIVE', 'SUPERSEDED', 'REJECTED', 'DEFERRED'];
        if ($content === false) {
            $this->errors[] = 'malformed-decision-index: cannot read index file';
            return [];
        }

        $lines = explode("\n", $this->visibleMarkdownText($content));
        $expectedHeader = ['Decision ID', 'Title', 'Status', 'Scope / Concern', 'Decision Record', 'Canonical Contract / Current Owner', 'Supersedes', 'Superseded By'];
        $headerIndex = null;
        $headerCells = null;
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!str_starts_with(trim($line), '|')) {
                continue;
            }
            $headerCells = $this->parseDecisionIndexRow($line);
            $headerIndex = $index;
            break;
        }
        if ($headerIndex === null || $headerCells !== $expectedHeader) {
            $this->errors[] = 'malformed-decision-index: missing or invalid canonical table header';
            return [];
        }

        $separatorIndex = $headerIndex + 1;
        $separatorCells = isset($lines[$separatorIndex]) ? $this->parseDecisionIndexRow($lines[$separatorIndex]) : null;
        if ($separatorCells === null || count($separatorCells) !== count($expectedHeader)
            || array_filter($separatorCells, static fn(string $cell): bool => preg_match('/^:?-{3,}:?$/D', $cell) !== 1) !== []
        ) {
            $this->errors[] = 'malformed-decision-index: missing or invalid table separator';
            return [];
        }

        $tableEnded = false;
        for ($lineIndex = $separatorIndex + 1; $lineIndex < count($lines); $lineIndex++) {
            $line = $lines[$lineIndex];
            if (trim($line) === '') {
                continue;
            }
            if (!str_starts_with(trim($line), '|')) {
                if (str_contains($line, '|') && preg_match('/\bDEC-[A-Za-z0-9-]+\b/', $line, $malformedId) === 1) {
                    $decisionId = $malformedId[0];
                    $this->errors[] = isset($seenIds[$decisionId])
                        ? "duplicate-decision-id: {$decisionId}"
                        : "malformed-decision-index-row: {$decisionId} is not a table row";
                    $seenIds[$decisionId] = true;
                }
                $tableEnded = true;
                continue;
            }
            if ($tableEnded) {
                $this->errors[] = 'malformed-decision-index: non-contiguous table data row';
            }

            $cols = $this->parseDecisionIndexRow($line);
            $rawCells = explode('|', trim($line, '|'));
            $decisionId = $cols[0] ?? trim($rawCells[0] ?? '', " `\t");
            if ($decisionId === '' || $decisionId === 'Decision ID') {
                $this->errors[] = 'malformed-decision-index-row: missing or invalid Decision ID';
            } elseif (isset($seenIds[$decisionId])) {
                $this->errors[] = "duplicate-decision-id: {$decisionId}";
            } else {
                $seenIds[$decisionId] = true;
            }

            if ($cols === null || count($cols) !== count($expectedHeader)) {
                $count = $cols === null ? count($rawCells) : count($cols);
                $this->errors[] = "malformed-decision-index-row: {$decisionId} expected 8 columns, got {$count}";
                continue;
            }

            [$decisionId, $title, $rawStatus, $scopeConcern, $recordCell, $canonicalOwner] = array_slice($cols, 0, 6);
            $status = $rawStatus;
            if ($title === '' || $status === '' || $scopeConcern === '' || $recordCell === '' || $canonicalOwner === '') {
                $this->errors[] = "malformed-decision-index-row: {$decisionId} has an empty required cell";
            }
            if (!in_array($status, $recognizedStatuses, true)) {
                $this->errors[] = "invalid-decision-status: {$decisionId} has unrecognized status '{$status}'";
            }

            if ($status === 'ACTIVE') {
                $recordRel = $this->extractDecisionRecordPath($recordCell, $indexFile);
                if ($recordRel === null || $recordRel === '') {
                    $this->errors[] = "broken-decision-record-reference: {$decisionId} missing or unparseable record reference";
                    $exists = false;
                } else {
                    $fullRecordPath = $this->rootDir . '/' . $recordRel;
                    $exists = is_file($fullRecordPath);
                    if (!$exists) {
                        $this->errors[] = "missing-decision-record: {$decisionId} record file '{$recordRel}' does not exist";
                    }
                }

                $activeDecisions[] = [
                    'canonical_contract_owner' => $canonicalOwner,
                    'decision_id' => $decisionId,
                    'decision_record' => $recordRel ?? $recordCell,
                    'record_exists' => $exists,
                    'scope_concern' => $scopeConcern,
                    'status' => 'ACTIVE',
                    'title' => $title,
                ];
            }
        }

        usort($activeDecisions, static fn(array $a, array $b): int => strcmp($a['decision_id'], $b['decision_id']));
        return $activeDecisions;
    }

    /** @return list<string>|null */
    private function parseDecisionIndexRow(string $line): ?array
    {
        $line = trim($line);
        if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
            return null;
        }
        $cells = array_map(static fn(string $cell): string => trim($cell, " `\t"), explode('|', substr($line, 1, -1)));
        return $cells;
    }

    private function extractDecisionRecordPath(string $cell, string $indexFile): ?string
    {
        $consumerRoot = realpath($this->rootDir);
        $expectedDocsDirectory = $this->rootDir . '/docs';
        $expectedDecisionDirectory = $expectedDocsDirectory . '/decisions';
        $docsRealPath = realpath($expectedDocsDirectory);
        $decisionDirectory = realpath($this->rootDir . '/docs/decisions');
        $indexRealPath = realpath($indexFile);
        if ($consumerRoot === false || $docsRealPath !== $expectedDocsDirectory
            || $decisionDirectory !== $expectedDecisionDirectory || $indexRealPath === false
            || !$this->isPathWithin($decisionDirectory, $consumerRoot)
            || !$this->isPathWithin($indexRealPath, $decisionDirectory)
        ) {
            return null;
        }

        $rawPath = null;
        if (preg_match('/\[.*?\]\((.*?)\)/', $cell, $m)) {
            $rawPath = trim(explode('—', $m[1])[0]);
        } elseif (str_ends_with($cell, '.md')) {
            $rawPath = trim($cell);
        }

        if ($rawPath === null || $rawPath === '' || str_contains($rawPath, '\\')
            || str_contains($rawPath, '?') || str_contains($rawPath, '#')
            || str_starts_with($rawPath, '/') || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $rawPath)
        ) {
            return null;
        }
        $rawPath = preg_replace('~^\./~', '', $rawPath) ?? $rawPath;
        if ($rawPath === '' || str_contains($rawPath, '//')) {
            return null;
        }
        foreach (explode('/', $rawPath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }
        if (!str_ends_with(strtolower($rawPath), '.md')) {
            return null;
        }

        $resolved = realpath($decisionDirectory . '/' . $rawPath);
        if ($resolved === false || !is_file($resolved) || !$this->isPathWithin($resolved, $decisionDirectory)
            || !$this->isPathWithin($resolved, $consumerRoot)
        ) {
            return null;
        }
        return $this->toRelativePath($resolved);
    }

    private function isPathWithin(string $path, string $directory): bool
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        return str_starts_with($path, $directory . DIRECTORY_SEPARATOR);
    }

    /**
     * @return list<array{kind: string, local_path: string, sha256: string, upstream_path: string}>|null
     */
    private function extractAndVerifyOperationalAssets(
        string $content,
        ?string $defaultAdoptionCommit = null,
        array $exceptions = [],
        bool $canonicalSourceVerified = false,
    ): ?array {
        // Resolve only canonical, exact-format operational-asset exception records.
        $authoritativeSourceIdentity = $defaultAdoptionCommit;
        $allValidRecords = [];
        $invalidOperationalException = false;
        foreach ($exceptions as $exception) {
            $ex = $exception['record_line'];
            $declaresOperationalException = $exception['declares_operational_asset'];
            if ($declaresOperationalException) {
                if (!$exception['canonical_list_marker'] || !$exception['canonical_whitespace']) {
                    $this->errors[] = $exception['format_error'];
                    $invalidOperationalException = true;
                    continue;
                }
                $record = $this->parseOperationalAssetException($ex);
                if ($record === null) {
                    preg_match_all('/[0-9a-fA-F]{40}/', $ex, $badRecordShas);
                    $this->errors[] = count(array_unique($badRecordShas[0])) > 1
                        ? 'ambiguous-operational-asset-exception: multiple commit SHAs in canonical record'
                        : 'invalid-operational-asset-exception: malformed or incomplete canonical record';
                    $invalidOperationalException = true;
                    continue;
                }
                $allValidRecords[] = $record;
            }
        }
        $seenExceptionPairs = [];
        foreach ($allValidRecords as $record) {
            $pair = $record['upstream_path'] . "\0" . $record['local_path'];
            if (isset($seenExceptionPairs[$pair])) {
                $this->errors[] = 'ambiguous-operational-asset-exception: duplicate or conflicting record for exact path pair';
                $invalidOperationalException = true;
                continue;
            }
            $seenExceptionPairs[$pair] = true;
            if (!$this->validateConsumerExceptionDecision($record['decision_id'], $record)) {
                $this->errors[] = "invalid-operational-asset-exception: Decision-ID {$record['decision_id']} is not an indexed active consumer decision with matching approval scope";
                $invalidOperationalException = true;
                continue;
            }
        }
        if ($invalidOperationalException) {
            $authoritativeSourceIdentity = null;
            $allValidRecords = [];
        }

        $sets = [];
        foreach ($this->manifestSections($content, '/^Pinned Operational Assets Set$/i', includeFenced: false) as $section) {
            $sets[] = $this->verifyOperationalAssetInventory($section, $authoritativeSourceIdentity, $allValidRecords, $canonicalSourceVerified);
        }
        return $this->consistentManifestInventory($sets, 'conflicting-manifest-section: Pinned Operational Assets Set');
    }

    /** @return list<array{kind: string, local_path: string, sha256: string, upstream_path: string}> */
    private function verifyOperationalAssetInventory(
        string $section,
        ?string $authoritativeSourceIdentity,
        array $allValidRecords,
        bool $canonicalSourceVerified,
    ): array {
        $sectionBody = trim($section);
        if ($sectionBody === '') {
            $this->errors[] = 'malformed-operational-assets-inventory-empty';
            return [];
        }

        $lines = explode("\n", $sectionBody);
        $headerFound = false;
        $separatorFound = false;
        $assets = [];
        $seenLocalPaths = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (!$headerFound) {
                if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
                    $this->errors[] = "unsupported-or-ambiguous-operational-assets-representation: unexpected non-table content before header: '{$line}'";
                    return [];
                }

                $cols = array_map('trim', explode('|', trim($line, '|')));
                $normalizedCols = array_map(static fn(string $c): string => strtolower(trim($c, '` *')), $cols);
                if ($normalizedCols === ['kind', 'upstream path', 'local path', 'sha-256']) {
                    $headerFound = true;
                    continue;
                }
                $this->errors[] = 'unsupported-or-ambiguous-operational-assets-representation: invalid table header';
                return [];
            }

            if (!$separatorFound) {
                if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
                    $this->errors[] = "unsupported-or-ambiguous-operational-assets-representation: missing or invalid table separator: '{$line}'";
                    return [];
                }

                $sepCols = array_map('trim', explode('|', trim($line, '|')));
                if (count($sepCols) !== 4) {
                    $this->errors[] = 'unsupported-or-ambiguous-operational-assets-representation: missing or invalid table separator: expected 4 separator columns';
                    return [];
                }

                $validSep = true;
                foreach ($sepCols as $sc) {
                    if (!preg_match('/^:?-+:?$/', $sc)) {
                        $validSep = false;
                        break;
                    }
                }

                if (!$validSep) {
                    $this->errors[] = "unsupported-or-ambiguous-operational-assets-representation: missing or invalid table separator: '{$line}'";
                    return [];
                }

                $separatorFound = true;
                continue;
            }

            if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
                $this->errors[] = "unsupported-or-ambiguous-operational-assets-representation: unexpected non-table content in declared inventory: '{$line}'";
                continue;
            }

            if (preg_match('/^\|[-:\s|]+$/', $line)) {
                $this->errors[] = 'unsupported-or-ambiguous-operational-assets-representation: misplaced table separator';
                continue;
            }

            $cols = array_map(static fn(string $c): string => trim($c, "` \t"), explode('|', trim($line, '|')));
            if (count($cols) !== 4) {
                $this->errors[] = 'unsupported-or-ambiguous-operational-assets-representation: expected 4 columns, got ' . count($cols);
                continue;
            }

            [$kind, $upstreamPath, $localPath, $sha256] = $cols;
            $assetSourceIdentity = $authoritativeSourceIdentity;
            if ($allValidRecords !== []) {
                $matchingExceptions = array_values(array_filter(
                    $allValidRecords,
                    static fn(array $record): bool
                    => $record['upstream_path'] === $upstreamPath && $record['local_path'] === $localPath,
                ));
                if (count($matchingExceptions) > 1) {
                    $this->errors[] = 'ambiguous-operational-asset-exception: multiple records apply to the same exact path pair';
                    $assetSourceIdentity = null;
                } elseif (count($matchingExceptions) === 1) {
                    $assetSourceIdentity = $matchingExceptions[0]['source_commit'];
                }
            }

            $allowedKinds = ['skill', 'deterministic-helper', 'provider-adapter'];
            if (!in_array($kind, $allowedKinds, true)) {
                $this->errors[] = "unknown-operational-asset-kind: {$kind} ({$localPath})";
            }

            if (!preg_match('/^[0-9a-fA-F]{64}$/', $sha256)) {
                $this->errors[] = "malformed-operational-asset-sha256: {$sha256} ({$localPath})";
            }

            if (!$this->isValidRelativePath($localPath)) {
                $this->errors[] = "invalid-operational-asset-path: {$localPath}";
                continue;
            }

            if (!$this->isValidRelativePath($upstreamPath)) {
                $this->errors[] = "malformed-operational-asset-upstream-path: {$upstreamPath}";
            }

            if (isset($seenLocalPaths[$localPath])) {
                $this->errors[] = "duplicate-operational-asset: {$localPath}";
            }
            $seenLocalPaths[$localPath] = true;

            $fullPath = $this->rootDir . '/' . $localPath;
            if (!is_file($fullPath)) {
                $this->errors[] = "missing-operational-asset: {$localPath}";
            } else {
                $realLocal = realpath($fullPath);
                if ($realLocal === false || (!str_starts_with($realLocal, $this->rootDir . '/') && $realLocal !== $this->rootDir)) {
                    $this->errors[] = "invalid-operational-asset-path: {$localPath} resolves outside repository";
                } else {
                    $actualSha = hash_file('sha256', $realLocal);
                    if ($actualSha === false || strtolower($actualSha) !== strtolower($sha256)) {
                        $this->errors[] = "operational-asset-sha-mismatch: {$localPath}";
                    }

                    // Explicit manifest-validation mode: verify against canonical source repository checkout
                    if ($this->validationMode === 'manifest-validation' && $canonicalSourceVerified && $this->sourceRootDir !== null
                        && $assetSourceIdentity !== null && preg_match('/^[0-9a-fA-F]{40}$/', $assetSourceIdentity)
                        && $this->verifyExactSourceCommit($this->sourceRootDir, $assetSourceIdentity)
                    ) {
                        $upstreamObject = $assetSourceIdentity . ':' . $upstreamPath;
                        $typeCheckCmd = sprintf('git --no-replace-objects -C %s cat-file -t %s 2>/dev/null', escapeshellarg($this->sourceRootDir), escapeshellarg($upstreamObject));
                        $typeOut = [];
                        exec($typeCheckCmd, $typeOut, $typeRet);
                        $objectType = trim(implode('', $typeOut));
                        if ($typeRet !== 0) {
                            $this->errors[] = "missing-canonical-source-asset: {$upstreamPath} not found at commit {$assetSourceIdentity}";
                        } elseif ($objectType !== 'blob') {
                            $this->errors[] = "invalid-canonical-source-asset-type: {$upstreamPath} at commit {$assetSourceIdentity} is '{$objectType}', expected 'blob'";
                        } else {
                            $cmdShow = sprintf('git --no-replace-objects -C %s cat-file blob %s', escapeshellarg($this->sourceRootDir), escapeshellarg($upstreamObject));
                            $resShow = $this->runCommand($cmdShow);
                            if ($resShow['exit_code'] !== 0 || !$resShow['read_success'] || $resShow['stdout'] === null) {
                                $this->errors[] = "failed-reading-canonical-source-asset: cannot read blob for {$upstreamPath} at commit {$assetSourceIdentity}";
                            } else {
                                $upstreamSha = hash('sha256', $resShow['stdout']);
                                if (strtolower($upstreamSha) !== strtolower($sha256)) {
                                    $this->errors[] = "operational-asset-sha-mismatch: authoritative upstream content for {$localPath} does not match recorded SHA-256";
                                }
                            }
                        }
                    }
                }
            }

            $assets[] = [
                'kind' => $kind,
                'local_path' => $localPath,
                'sha256' => strtolower($sha256),
                'upstream_path' => $upstreamPath,
            ];
        }

        if (!$headerFound) {
            $this->errors[] = 'unsupported-or-ambiguous-operational-assets-representation: missing table header';
            return [];
        }

        if (!$separatorFound) {
            $this->errors[] = 'unsupported-or-ambiguous-operational-assets-representation: missing table separator';
            return [];
        }

        if (count($assets) === 0) {
            $this->errors[] = 'malformed-operational-assets-inventory-empty: declared inventory table contains no asset rows';
            return [];
        }

        usort($assets, static fn(array $a, array $b): int => strcmp($a['local_path'], $b['local_path']));
        return $assets;
    }

    private function isValidRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[a-zA-Z]:/', $path)) {
            return false;
        }

        $segments = explode('/', str_replace('\\', '/', $path));
        foreach ($segments as $seg) {
            if ($seg === '.' || $seg === '..') {
                return false;
            }
        }

        return true;
    }

    /** @return array{decision_id:string,upstream_path:string,local_path:string,source_commit:string,approved_on:string,reason:string}|null */
    private function parseOperationalAssetException(string $line): ?array
    {
        $pattern = '/^Type=OPERATIONAL_ASSET_MIXED_PINNING; State=APPROVED_AND_DOCUMENTED; Decision-ID=(DEC-[0-9]{3}); Authority=Project Owner; Upstream-Path=([A-Za-z0-9._\/-]+); Local-Path=([A-Za-z0-9._\/-]+); Source-Commit=([0-9a-f]{40}); Approved-On=([0-9]{4}-[0-9]{2}-[0-9]{2}); Reason=(\S(?:[^\x00-\x1F\x7F;`]*\S)?)$/D';
        if (!preg_match($pattern, $line, $m) || !checkdate((int) substr($m[5], 5, 2), (int) substr($m[5], 8, 2), (int) substr($m[5], 0, 4))) {
            return null;
        }
        $canonicalPath = static fn(string $path): bool
            => preg_match('/^[A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)*$/', $path) === 1;
        if (!$canonicalPath($m[2]) || !$canonicalPath($m[3]) || !$this->isValidRelativePath($m[2]) || !$this->isValidRelativePath($m[3])) {
            return null;
        }
        return ['decision_id' => $m[1], 'upstream_path' => $m[2], 'local_path' => $m[3], 'source_commit' => $m[4], 'approved_on' => $m[5], 'reason' => $m[6]];
    }

    /** Mechanical checks only; decision meaning remains subject to review. */
    private function validateConsumerExceptionDecision(string $decisionId, array $record): bool
    {
        $index = $this->rootDir . '/docs/decisions/DECISIONS_INDEX.md';
        $expectedDecisionDirectory = $this->rootDir . '/docs/decisions';
        $decisionDirectory = realpath($expectedDecisionDirectory);
        $indexRealPath = realpath($index);
        if ($decisionDirectory !== $expectedDecisionDirectory || $indexRealPath === false || !is_file($indexRealPath)
            || !$this->isPathWithin($indexRealPath, $decisionDirectory)
        ) {
            return false;
        }
        $matches = [];
        foreach ($this->parseAndValidateDecisionIndex($index) as $decision) {
            if ($decision['decision_id'] === $decisionId && $decision['status'] === 'ACTIVE' && $decision['record_exists']) {
                $matches[] = $decision;
            }
        }
        if (count($matches) !== 1) {
            return false;
        }
        $path = realpath($this->rootDir . '/' . $matches[0]['decision_record']);
        if ($path === false || !is_file($path) || !$this->isPathWithin($path, $decisionDirectory)
            || !$this->isPathWithin($path, $this->rootDir)
        ) {
            return false;
        }
        $body = file_get_contents($path);
        if ($body === false) {
            return false;
        }

        $expected = [
            'Decision ID' => $decisionId,
            'Status' => 'ACTIVE',
            'Decision Authority' => 'Project Owner',
            'Upstream Path' => $record['upstream_path'],
            'Local Path' => $record['local_path'],
            'Source Commit' => $record['source_commit'],
            'Approved-On' => $record['approved_on'],
            'Reason' => $record['reason'],
        ];
        $found = [];
        $inMetadata = false;
        $reservedFields = array_keys($expected);
        $reservedPattern = implode('|', array_map(static fn(string $field): string => preg_quote($field, '/'), $reservedFields));
        foreach (explode("\n", $this->visibleMarkdownText($body)) as $lineNumber => $line) {
            if ($lineNumber === 0 && preg_match('/^#\s+.+/', trim($line))) {
                $inMetadata = true;
                continue;
            }
            if (preg_match('/^##\s+/', trim($line))) {
                break;
            }
            if (!$inMetadata) {
                continue;
            }
            if (!preg_match('/^\s*(?:[-*+]\s+)?\*\*(' . $reservedPattern . '):\*\*\s*(.*?)\s*$/D', $line, $m)) {
                if (preg_match('/^\s*(?:[-*+]\s+)?(?:\*\*)?(' . $reservedPattern . ')(?:\*\*)?\s*:/', $line, $malformed)) {
                    $this->errors[] = "invalid-operational-asset-exception: Decision-ID {$decisionId} has malformed or duplicated reserved metadata field {$malformed[1]}";
                    return false;
                }
                continue;
            }
            $field = $m[1];
            if (isset($found[$field]) || !preg_match('/^`([^`]*)`$/D', $m[2], $valueMatch)) {
                $this->errors[] = "invalid-operational-asset-exception: Decision-ID {$decisionId} has malformed or duplicated reserved metadata field {$field}";
                return false;
            }
            $found[$field] = $valueMatch[1];
        }
        if (count($found) !== count($expected)) {
            return false;
        }
        foreach ($expected as $field => $expectedValue) {
            if (!array_key_exists($field, $found) || $found[$field] !== $expectedValue) {
                return false;
            }
        }
        return true;
    }

    /** @return list<array{display_line:string,record_line:string,canonical_list_marker:bool,canonical_whitespace:bool,declares_operational_asset:bool,format_error:string}> */
    private function extractExceptionsOverrides(string $content): array
    {
        $exceptions = [];
        $lines = preg_split('/\r\n|\n/', $content);
        if (!is_array($lines)) {
            return [];
        }

        $canonicalHeadings = [];
        $relatedHeadings = [];
        foreach ($lines as $index => $line) {
            if (!preg_match('/^##[ \t]+(.+?)[ \t]*$/D', $line, $heading)) {
                continue;
            }
            $title = $heading[1];
            if ($title === 'Explicit Exceptions/Overrides') {
                $canonicalHeadings[] = $index;
            } elseif (preg_match('/exceptions|overrides/i', $title)) {
                $relatedHeadings[] = [$index, $title];
            }
        }

        if (count($canonicalHeadings) > 1 || count($relatedHeadings) > 0) {
            $this->errors[] = 'ambiguous-operational-asset-exceptions-section: duplicate or non-canonical exceptions/overrides section';
            return [];
        }
        if (count($canonicalHeadings) !== 1) {
            return [];
        }

        $start = $canonicalHeadings[0] + 1;
        $end = count($lines);
        for ($i = $start; $i < count($lines); $i++) {
            if (preg_match('/^##[ \t]+/', $lines[$i])) {
                $end = $i;
                break;
            }
        }

        $bodyLines = array_slice($lines, $start, $end - $start);
        $nonEmptyBodyLines = array_values(array_filter($bodyLines, static fn(string $line): bool => $line !== ''));
        if ($nonEmptyBodyLines === ['None'] || $nonEmptyBodyLines === ['`None`']) {
            return [];
        }

        foreach ($bodyLines as $rawLine) {
            if (preg_match('/^[ \t]*$/D', $rawLine)) {
                continue;
            }

            $declarationPrefix = '^[ \t]*(?:(?:[-*+][ \t]+))*';
            $targetTypeField = 'Type[ \t]*=[ \t]*OPERATIONAL_ASSET_';
            $knownRecordFields = '(?:State|Decision-ID|Authority|Upstream-Path|Local-Path|Source-Commit|Approved-On|Reason)';
            $typeDeclaration = preg_match('/' . $declarationPrefix . $targetTypeField . '/i', $rawLine) === 1
                || preg_match('/' . $declarationPrefix . $knownRecordFields . '[ \t]*=[^;\r\n]*;[ \t]*' . $targetTypeField . '/i', $rawLine) === 1;
            $isListItem = preg_match('/^[ \t]*[*+-][ \t]/', $rawLine) === 1;
            if (self::isEmptyInventoryMarker($rawLine)) {
                continue;
            }
            if (!$typeDeclaration && !$isListItem) {
                if (self::isManifestInventoryRow($rawLine)) {
                    $this->rejectManifestInventoryRow('Explicit Exceptions/Overrides', $rawLine);
                }
                continue;
            }
            if (!$typeDeclaration && self::isManifestProseListItem($rawLine)) {
                continue;
            }
            $canonicalListMarker = !$typeDeclaration || str_starts_with($rawLine, '- ');
            $canonicalWhitespace = $canonicalListMarker
                && !str_starts_with($rawLine, '-  ')
                && !str_ends_with($rawLine, ' ')
                && !str_ends_with($rawLine, "\t");
            $recordLine = str_starts_with($rawLine, '- ') ? substr($rawLine, 2) : $rawLine;
            $formatError = $typeDeclaration && !$canonicalListMarker
                ? "invalid-operational-asset-exception: declaration must begin exactly with '- '"
                : ($typeDeclaration && !$canonicalWhitespace
                    ? 'invalid-operational-asset-exception: declaration contains non-canonical whitespace'
                    : 'invalid-operational-asset-exception: malformed or incomplete canonical record');
            $exceptions[] = [
                'display_line' => $rawLine,
                'record_line' => $recordLine,
                'canonical_list_marker' => $canonicalListMarker,
                'canonical_whitespace' => $canonicalWhitespace,
                'declares_operational_asset' => $typeDeclaration,
                'format_error' => $formatError,
            ];
        }
        usort($exceptions, static fn(array $a, array $b): int => strcmp($a['display_line'], $b['display_line']));
        return $exceptions;
    }

    private function hasErrorPrefix(string $prefix): bool
    {
        foreach ($this->errors as $err) {
            if (str_starts_with($err, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $excludeDirs
     * @return list<string>
     */
    private function findFilesByName(string $dir, string $fileName, array $excludeDirs): array
    {
        $matches = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                static function (SplFileInfo $current) use ($excludeDirs): bool {
                    if ($current->isDir()) {
                        return !in_array($current->getFilename(), $excludeDirs, true);
                    }
                    return true;
                },
            ),
        );

        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isFile() && $fileInfo->getFilename() === $fileName) {
                $matches[] = $fileInfo->getPathname();
            }
        }

        return $matches;
    }

    private function toRelativePath(string $absPath): string
    {
        if (str_starts_with($absPath, $this->rootDir . '/')) {
            return substr($absPath, strlen($this->rootDir) + 1);
        }
        return $absPath;
    }

    /**
     * Executes a shell command and captures stdout raw bytes along with exit code and stream read status.
     *
     * @return array{exit_code: int, stdout: ?string, stderr: ?string, read_success: bool}
     */
    private function runCommand(string $command): array
    {
        if (getenv('MAATIFY_TEST_SEAM_FAIL_READ') === '1' && str_contains($command, 'cat-file blob')) {
            return [
                'exit_code' => 0,
                'stdout' => null,
                'stderr' => 'simulated stream read failure',
                'read_success' => false,
            ];
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return [
                'exit_code' => -1,
                'stdout' => null,
                'stderr' => 'Failed to execute command',
                'read_success' => false,
            ];
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        $readSuccess = ($stdout !== false);

        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout === false ? null : $stdout,
            'stderr' => $stderr === false ? null : $stderr,
            'read_success' => $readSuccess,
        ];
    }
}

// Minimal CLI Execution Entry Point
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $explicitRoot = null;
    $validationMode = 'reconciliation';
    $sourceRoot = null;

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if (str_starts_with($arg, '--root=')) {
            $explicitRoot = substr($arg, 7);
        } elseif (str_starts_with($arg, '--mode=')) {
            $validationMode = substr($arg, 7);
        } elseif (str_starts_with($arg, '--source-root=')) {
            $sourceRoot = substr($arg, 14);
        } elseif ($arg === '--help' || $arg === '-h') {
            echo "Usage: php maatify-governance-context.php [--root=<dir>] [--mode=<reconciliation|manifest-validation|skill-assets>] [--source-root=<dir>]\n\n";
            echo "Options:\n";
            echo "  --root=<dir>         Target repository root directory (default: current working tree).\n";
            echo "  --mode=<mode>        Validation mode: 'reconciliation' (default), 'manifest-validation', or central 'skill-assets'.\n";
            echo "  --source-root=<dir>  Local canonical standards checkout directory (required for manifest-validation).\n";
            echo "  --help, -h           Show this help message.\n";
            exit(0);
        } else {
            $errorOut = [
                'errors' => ["unknown-cli-argument: {$arg}"],
                'mechanical_status' => 'INVALID',
            ];
            echo json_encode($errorOut, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            exit(1);
        }
    }

    if (!in_array($validationMode, ['reconciliation', 'manifest-validation', 'skill-assets'], true)) {
        $errorOut = [
            'errors' => ["unknown-or-invalid-validation-mode: {$validationMode}"],
            'mechanical_status' => 'INVALID',
        ];
        echo json_encode($errorOut, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        exit(1);
    }

    $repoRoot = GovernanceContextHelper::resolveRepositoryRoot($explicitRoot);
    if ($repoRoot === null) {
        $errorOut = [
            'errors' => ['repository-root-not-found'],
            'mechanical_status' => 'INVALID',
        ];
        echo json_encode($errorOut, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        exit(1);
    }

    try {
        $helper = new GovernanceContextHelper($repoRoot, $validationMode, $sourceRoot);
        $result = $helper->inspect();
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        exit($result['mechanical_status'] === 'VALID' ? 0 : 1);
    } catch (Throwable $e) {
        $errorOut = [
            'errors' => [$e->getMessage()],
            'mechanical_status' => 'INVALID',
        ];
        echo json_encode($errorOut, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        exit(1);
    }
}
