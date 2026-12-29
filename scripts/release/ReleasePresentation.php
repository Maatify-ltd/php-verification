<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling\Release;

/**
 * The mechanical part of the release presentation checks: facts that a program can decide from the files of one
 * archive. What the documents mean stays with the Lead's review, which this class neither performs nor replaces.
 */
final readonly class ReleasePresentation
{
    /** Obligations with a mechanical component (CI_WORKFLOW_STANDARD 2.5.1). All of them must pass. */
    public const array MECHANICAL = ['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-CL-STRUCT', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'];

    /** Obligations with a semantic component: the Lead reads the files and records the verdict. */
    public const array LEAD_REVIEW = ['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE', 'RP-NO-FALSE-PUB', 'RP-TIME-SCOPE', 'RP-CL-SEMANTIC'];

    /**
     * The lines a release must carry, whole and exactly once, by obligation and file.
     *
     * @return array<string, array{file: string, lines: list<string>}>
     */
    public static function requiredLines(ReleaseTarget $target): array
    {
        return [
            'RP-ID-TARGET' => ['file' => 'README.md', 'lines' => [
                sprintf('This release artifact targets %s `%s`.', $target->lifecycle(), $target->version),
            ]],
            'RP-INSTALL' => ['file' => 'README.md', 'lines' => [
                'The install command resolves only after this exact version is published.',
                sprintf('composer require %s:%s', ReleaseTarget::PACKAGE, $target->version),
            ]],
            'RP-SEC-LIFECYCLE' => ['file' => 'SECURITY.md', 'lines' => [
                sprintf('This security policy accompanies the %s target `%s`.', $target->lifecycle(), $target->version),
            ]],
        ];
    }

    /**
     * @param array<string, string> $files Contents by path.
     * @return array<string, list<string>> Problems by obligation; an empty list is a pass.
     */
    public static function problems(ReleaseTarget $target, array $files): array
    {
        $problems = [
            'RP-MANIFEST' => self::manifest($files['composer.json'] ?? ''),
            'RP-CL-STRUCT' => self::changelog($target, $files['CHANGELOG.md'] ?? ''),
        ];

        foreach (self::requiredLines($target) as $obligation => $required) {
            $lines = array_count_values(explode("\n", $files[$required['file']] ?? ''));
            $problems[$obligation] = [];

            foreach ($required['lines'] as $line) {
                if (($lines[$line] ?? 0) !== 1) {
                    $problems[$obligation][] = sprintf('%s has the line "%s" %d times, not once', $required['file'], $line, $lines[$line] ?? 0);
                }
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function manifest(string $json): array
    {
        $manifest = json_decode($json, true);

        if (!is_array($manifest)) {
            return ['composer.json is not a JSON object'];
        }

        $problems = [];

        foreach (['name' => ReleaseTarget::PACKAGE, 'type' => 'library', 'license' => 'proprietary'] as $key => $value) {
            if (($manifest[$key] ?? null) !== $value) {
                $problems[] = sprintf('composer.json: `%s` is not "%s"', $key, $value);
            }
        }

        if (array_key_exists('version', $manifest)) {
            $problems[] = 'composer.json has a `version`: the tag decides the version';
        }

        if (($manifest['autoload'] ?? null) !== ['psr-4' => ['Maatify\\Verification\\' => 'src/']]) {
            $problems[] = 'composer.json: `autoload` is not the PSR-4 map of src/';
        }

        return $problems;
    }

    /**
     * The section of the target is undated, appears once, and is the first release section, below `[Unreleased]` when
     * that is present.
     *
     * @return list<string>
     */
    private static function changelog(ReleaseTarget $target, string $changelog): array
    {
        $sections = array_values(array_filter(self::outsideCodeBlocks($changelog), static fn(string $line): bool => str_starts_with($line, '## [')));
        $heading = '## [' . $target->version . ']';
        $ofTarget = array_values(array_filter($sections, static fn(string $line): bool => str_starts_with($line, $heading)));
        $problems = [];

        if ($ofTarget !== [$heading]) {
            $problems[] = sprintf('CHANGELOG.md must have "%s" once and without a date; found: %s', $heading, $ofTarget === [] ? 'none' : implode(', ', $ofTarget));
        }

        if (($sections[0] ?? null) === '## [Unreleased]') {
            array_shift($sections);
        }

        if (in_array('## [Unreleased]', $sections, true)) {
            $problems[] = 'CHANGELOG.md: "## [Unreleased]" is not the first section';
        } elseif ($problems === [] && $sections[0] !== $heading) {
            $problems[] = sprintf('CHANGELOG.md: "%s" is not the first release section', $heading);
        }

        return $problems;
    }

    /**
     * A fenced example is not a section. A fence closes with the same character, at least as many times.
     *
     * @return list<string>
     */
    private static function outsideCodeBlocks(string $markdown): array
    {
        $lines = [];
        $fence = null;

        foreach (explode("\n", $markdown) as $line) {
            [$marker, $rest] = preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $match) === 1 ? [$match[1], trim($match[2])] : [null, ''];

            if ($fence === null && $marker === null) {
                $lines[] = $line;
            } elseif ($fence === null) {
                $fence = $marker;
            } elseif ($marker !== null && $marker[0] === $fence[0] && strlen($marker) >= strlen($fence) && $rest === '') {
                $fence = null;
            }
        }

        return $lines;
    }
}
