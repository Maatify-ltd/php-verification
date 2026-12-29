<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Release;

use Maatify\Verification\Tooling\Release\ReleaseArtifactVerifier;
use Maatify\Verification\Tooling\Release\ReleasePresentation;
use Maatify\Verification\Tooling\Release\ReleaseTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The release verification passes a sound commit and fails on each defect of what its two archives would ship. */
final class ReleaseArtifactVerifierTest extends TestCase
{
    /** @var list<ReleaseFixture> */
    private array $fixtures = [];

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $fixture) {
            $fixture->remove();
        }
    }

    /** @param array<string, string|null> $changes */
    private function fixture(array $changes = []): ReleaseFixture
    {
        return $this->fixtures[] = ReleaseFixture::create($changes);
    }

    /** @return list<string> */
    private static function arguments(ReleaseFixture $fixture, string $target = ReleaseFixture::TARGET): array
    {
        return ['--target=' . $target, '--sha=' . $fixture->sha(), '--evidence=' . $fixture->directory . '/evidence.json'];
    }

    public function testTheCommandPassesASoundCommitAndRetainsTheEvidence(): void
    {
        $fixture = $this->fixture();

        $result = $fixture->command('verify-release-artifact.php', ...self::arguments($fixture));

        self::assertSame(0, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('Mechanical result: PASS (not a release qualification)', $result['stdout']);
        self::assertStringContainsString('Left to the Lead: ' . implode(', ', ReleasePresentation::LEAD_REVIEW), $result['stdout']);

        $json = (string) file_get_contents($fixture->directory . '/evidence.json');
        self::assertStringContainsString('Evidence SHA-256: ' . hash('sha256', $json), $result['stdout']);
        $evidence = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($evidence);
        self::assertSame([ReleaseTarget::PACKAGE, ReleaseFixture::TARGET, $fixture->sha(), $fixture->git('rev-parse', 'HEAD^{tree}'), 'PASS'], [$evidence['package'], $evidence['target'], $evidence['sha'], $evidence['tree'], $evidence['mechanical']]);
        self::assertIsArray($evidence['components']);
        self::assertSame(ReleasePresentation::MECHANICAL, array_keys($evidence['components']));
        self::assertIsArray($evidence['archives']);

        foreach (['git', 'composer'] as $label) {
            $archive = $evidence['archives'][$label] ?? null;
            self::assertIsArray($archive);
            self::assertIsArray($archive['files']);
            self::assertSame(hash('sha256', "<?php\n"), $archive['files']['src/A.php'] ?? null, $label);
            self::assertArrayNotHasKey('AGENTS.md', $archive['files'], $label);
            self::assertArrayNotHasKey('scripts/release/verify-release-artifact.php', $archive['files'], $label);
        }

        self::assertSame(['.', '..'], scandir($fixture->directory . '/tmp'), 'The temporary directory is removed.');
    }

    public function testTheCommandFailsAnUnpreparedCommitAndSaysWhy(): void
    {
        $fixture = $this->fixture(['CHANGELOG.md' => "## [Unreleased]\n"]);

        $result = $fixture->command('verify-release-artifact.php', ...self::arguments($fixture));

        self::assertSame(1, $result['status']);
        self::assertMatchesRegularExpression('/^RP-CL-STRUCT +FAIL$/m', $result['stdout']);
        self::assertMatchesRegularExpression('/^RP-FILES +PASS$/m', $result['stdout']);
        self::assertStringContainsString('Mechanical result: FAIL', $result['stdout']);
    }

    public function testTheCommandRefusesWrongArgumentsAndNeverReplacesEvidence(): void
    {
        $fixture = $this->fixture();
        [$target, $sha, $evidence] = self::arguments($fixture);

        foreach ([[], [$target, $sha], ['--target=^1.0', $sha, $evidence], [$target, '--sha=' . substr($fixture->sha(), 0, 12), $evidence], [$target, $sha, $evidence, 'extra']] as $arguments) {
            self::assertSame(64, $fixture->command('verify-release-artifact.php', ...$arguments)['status'], implode(' ', $arguments));
        }

        file_put_contents($fixture->directory . '/evidence.json', 'kept');
        self::assertSame(64, $fixture->command('verify-release-artifact.php', $target, $sha, $evidence)['status']);
        self::assertSame('kept', file_get_contents($fixture->directory . '/evidence.json'));
    }

    /** @return array<string, array{array<string, string|null>, list<string>, string}> Changes, failed obligations, problem. */
    public static function defects(): array
    {
        $attributes = ReleaseFixture::soundFiles()['.gitattributes'];

        return [
            'a required document is not in the commit' => [['llms.txt' => null], ['RP-FILES'], 'git archive: missing required: llms.txt'],
            'a source file is not shipped' => [['.gitattributes' => $attributes . "/src/B.php export-ignore\n"], ['RP-FILES'], 'composer archive: missing: src/B.php'],
            'the deprecation registry is not shipped' => [['DEPRECATIONS.md' => "# D\n", '.gitattributes' => $attributes . "/DEPRECATIONS.md export-ignore\n"], ['RP-FILES'], 'git archive: missing: DEPRECATIONS.md'],
            'a development asset is shipped' => [['.gitattributes' => "/scripts/release export-ignore\n"], ['RP-DIST'], 'composer archive: prohibited present: AGENTS.md'],
            'only one archive ships a file' => [['notes.txt' => "x\n", 'composer.json' => ReleaseFixture::manifest(['archive' => ['exclude' => ['/notes.txt']]])], ['RP-DIST'], 'the two archives do not ship the same files: notes.txt'],
            'the archive rewrites a file' => [['notes.txt' => "\$Format:%H\$\n", '.gitattributes' => $attributes . "/notes.txt export-subst\n"], ['RP-DIST'], 'git archive: differs from the commit: notes.txt'],
            'a private key is shipped' => [['tests/key.txt' => "-----BEGIN RSA PRIVATE KEY-----\n"], ['RP-DIST'], 'git archive: looks like a secret or a machine-specific file: tests/key.txt'],
            'an environment file is shipped' => [['config/.env.local' => "A=1\n"], ['RP-DIST'], 'composer archive: looks like a secret or a machine-specific file: config/.env.local'],
        ];
    }

    /**
     * @param array<string, string|null> $changes
     * @param list<string> $failed
     */
    #[DataProvider('defects')]
    public function testADefectOfAnArchiveFailsItsObligationOnly(array $changes, array $failed, string $problem): void
    {
        $fixture = $this->fixture($changes);

        $evidence = (new ReleaseArtifactVerifier($fixture->root))->verify(ReleaseTarget::parse(ReleaseFixture::TARGET), $fixture->sha());

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertSame($failed, array_keys(array_filter($evidence['components'], static fn(array $component): bool => $component['status'] === 'FAIL')));
        self::assertContains($problem, $evidence['components'][$failed[0]]['problems']);
    }

    /** The archives come from the commit: nothing that exists only on this machine changes them. */
    public function testLocalFilesAndGitSettingsDoNotReachTheArchives(): void
    {
        $fixture = $this->fixture();
        ReleaseFixture::put($fixture->root . '/untracked.txt', "x\n");
        ReleaseFixture::put($fixture->root . '/.git/info/attributes', "/SECURITY.md export-ignore\n");
        ReleaseFixture::put($fixture->directory . '/attributes', "/LICENSE export-ignore\n");
        ReleaseFixture::put($fixture->directory . '/.gitconfig', "[core]\n\tattributesFile = " . $fixture->directory . "/attributes\n");

        $result = $fixture->command('verify-release-artifact.php', ...self::arguments($fixture));

        self::assertSame(0, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringNotContainsString('untracked.txt', (string) file_get_contents($fixture->directory . '/evidence.json'));
    }

    public function testATagOfTheTargetOnTheSameCommitIsNoObstacle(): void
    {
        $fixture = $this->fixture();
        $fixture->git('tag', 'v' . ReleaseFixture::TARGET);

        self::assertSame('PASS', (new ReleaseArtifactVerifier($fixture->root))->verify(ReleaseTarget::parse(ReleaseFixture::TARGET), $fixture->sha())['mechanical']);
    }

    /** @return array<string, array{callable(ReleaseFixture): string, string}> Prepares the case and returns the SHA to verify. */
    public static function wrongCheckouts(): array
    {
        return [
            'the checkout is at another commit' => [static function (ReleaseFixture $fixture): string {
                $sha = $fixture->sha();
                $fixture->commit();

                return $sha;
            }, 'The checkout is not at'],
            'a tracked file has a local change' => [static function (ReleaseFixture $fixture): string {
                ReleaseFixture::put($fixture->root . '/scripts/check-archive-content.php', "<?php\n");

                return $fixture->sha();
            }, 'local changes'],
            'the version is tagged on another commit' => [static function (ReleaseFixture $fixture): string {
                $fixture->git('tag', 'v' . ReleaseFixture::TARGET);

                return $fixture->commit();
            }, 'A version is never moved'],
            'the commit has a symbolic link' => [static function (ReleaseFixture $fixture): string {
                symlink('A.php', $fixture->root . '/src/Link.php');

                return $fixture->commit();
            }, 'src/Link.php is a symbolic link'],
        ];
    }

    /** @param callable(ReleaseFixture): string $prepare */
    #[DataProvider('wrongCheckouts')]
    public function testThereIsNoEvidenceWhenTheCommitItselfCannotBeVerified(callable $prepare, string $message): void
    {
        $fixture = $this->fixture();
        $sha = $prepare($fixture);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new ReleaseArtifactVerifier($fixture->root))->verify(ReleaseTarget::parse(ReleaseFixture::TARGET), $sha);
    }
}
