<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/**
 * Every `composer <script>` a current document tells the reader to run exists: a built-in Composer command or a
 * script of `composer.json`.
 */
final class DocumentedCommandsTest extends TestCase
{
    private const array BUILT_IN = ['install', 'update', 'validate', 'audit', 'check-platform-reqs', 'config', 'show', 'dump-autoload', 'require', 'remove', 'run-script', 'archive'];

    public function testEveryDocumentedComposerCommandExists(): void
    {
        $root = dirname(__DIR__, 3);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $scripts = array_keys(is_array($composer['scripts'] ?? null) ? $composer['scripts'] : []);

        foreach (['README.md', 'CONTRIBUTING.md', 'docs/guides/USAGE_GUIDE.md', 'VERIFICATION_PACKAGE_REFERENCE.md'] as $doc) {
            if (!is_file($root . '/' . $doc)) {
                continue;
            }

            preg_match_all('/\bcomposer ([a-z][a-z:-]*)/', (string) file_get_contents($root . '/' . $doc), $matches);

            foreach (array_unique($matches[1]) as $command) {
                if (in_array($command, ['require', 'remove'], true)) {
                    continue;
                }

                self::assertTrue(in_array($command, self::BUILT_IN, true) || in_array($command, $scripts, true), "$doc documents `composer $command`, which does not exist.");
            }
        }
    }
}
