<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Release;

use Maatify\Verification\Tooling\Release\PublishedArtifactVerifier;
use Maatify\Verification\Tooling\Release\ReleaseArtifactVerifier;
use Maatify\Verification\Tooling\Release\ReleaseTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The published verification installs from a real Composer repository on disk. It passes when the channel serves the
 * qualified files, and otherwise says whether the channel or the published content is at fault.
 */
final class PublishedArtifactVerifierTest extends TestCase
{
    /** One tagged sound release and its evidence, for every test that does not change the repository. */
    private static ReleaseFixture $sound;

    private static string $soundEvidence;

    /** @var list<ReleaseFixture> */
    private array $fixtures = [];

    public static function setUpBeforeClass(): void
    {
        self::$sound = ReleaseFixture::create();
        self::$sound->git('tag', 'v' . ReleaseFixture::TARGET);
        self::$soundEvidence = self::evidence(self::$sound);
    }

    public static function tearDownAfterClass(): void
    {
        self::$sound->remove();
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $fixture) {
            $fixture->remove();
        }
    }

    /**
     * A tagged release of its own, for a test that changes the repository.
     *
     * @param array<string, string|null> $changes
     */
    private function release(array $changes = []): ReleaseFixture
    {
        $this->fixtures[] = $fixture = ReleaseFixture::create($changes);
        $fixture->git('tag', 'v' . ReleaseFixture::TARGET);

        return $fixture;
    }

    private static function evidence(ReleaseFixture $fixture): string
    {
        return json_encode((new ReleaseArtifactVerifier($fixture->root))->verify(ReleaseTarget::parse(ReleaseFixture::TARGET), $fixture->sha()), JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function verify(ReleaseFixture $fixture, string $channel, ?string $evidence = null, ?string $sha256 = null): array
    {
        $evidence ??= self::$soundEvidence;

        return (new PublishedArtifactVerifier($fixture->root, null))->verify(ReleaseTarget::parse(ReleaseFixture::TARGET), $fixture->sha(), $channel, $evidence, $sha256 ?? hash('sha256', $evidence));
    }

    /** @param array<string, mixed> $report */
    private static function assertNotPass(string $cause, string $problem, array $report): void
    {
        self::assertSame(['NOT PASS', $cause], [$report['integrity'], $report['cause']], (string) json_encode($report));
        self::assertIsString($report['problem']);
        self::assertStringContainsString($problem, $report['problem']);
    }

    public function testTheQualifiedFilesServedAsDistPass(): void
    {
        $fixture = self::$sound;
        $evidence = self::$soundEvidence;

        $report = self::verify($fixture, $fixture->publish(), $evidence);

        self::assertSame(['PASS', null, null], [$report['integrity'], $report['cause'], $report['problem']], (string) json_encode($report));
        self::assertIsArray($report['installed']);
        self::assertSame(['v' . ReleaseFixture::TARGET, 'dist', 'vendor/' . ReleaseTarget::PACKAGE], [$report['installed']['version'], $report['installed']['mode'], $report['installed']['path']]);
        self::assertIsArray($report['installed']['dist']);
        self::assertSame($fixture->sha(), $report['installed']['dist']['reference']);
        self::assertIsArray($report['content']);
        $qualified = json_decode($evidence, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($qualified);
        self::assertIsArray($qualified['archives']);
        self::assertIsArray($qualified['archives']['git']);
        self::assertSame($qualified['archives']['git']['files'], $report['content']['files'], 'Every installed file is recorded.');
    }

    /** @return array<string, array{array<string, string|null>, string, string}> Served files, kind of difference, path. */
    public static function otherContents(): array
    {
        return [
            'a file is missing' => [['LICENSE' => null], 'missing', 'LICENSE'],
            'a file is changed' => [['src/A.php' => "<?php\n\n"], 'changed', 'src/A.php'],
            'a development asset is added' => [['.agents/skill.md' => "x\n"], 'unexpected', '.agents/skill.md'],
        ];
    }

    /** @param array<string, string|null> $served */
    #[DataProvider('otherContents')]
    public function testOtherFilesUnderTheRightReferenceAreAFaultOfTheChannel(array $served, string $difference, string $path): void
    {
        $fixture = self::$sound;

        $report = self::verify($fixture, $fixture->publish($served));

        self::assertNotPass('channel', 'not the qualified files', $report);
        self::assertIsArray($report['content']);
        self::assertSame([$path], $report['content'][$difference]);
    }

    public function testAReferenceToAnotherCommitIsAFaultOfTheChannel(): void
    {
        $fixture = self::$sound;
        $other = str_repeat('a', 40);

        $dist = $fixture->publish(metadata: ['dist' => ['type' => 'zip', 'url' => 'https://example.invalid/dist.zip', 'reference' => $other]]);
        self::assertNotPass('channel', 'does not point at the qualified commit', self::verify($fixture, $dist));

        $source = $fixture->publish(metadata: ['source' => ['type' => 'git', 'url' => $fixture->root, 'reference' => $other]]);
        self::assertNotPass('channel', 'does not point at the qualified commit', self::verify($fixture, $source));
    }

    public function testAChannelWithoutADistArchiveIsNotAcceptedAsASourceDelivery(): void
    {
        $fixture = self::$sound;
        $evidence = self::$soundEvidence;

        self::assertNotPass('channel', 'offers no dist archive', self::verify($fixture, $fixture->publish(metadata: ['dist' => null]), $evidence));
        self::assertNotPass('channel', 'offers no dist archive', self::verify($fixture, 'file://' . $fixture->root . '/.git', $evidence));
    }

    public function testADistArchiveThatCannotBeDownloadedIsNotReplacedByTheSource(): void
    {
        $fixture = self::$sound;

        $report = self::verify($fixture, $fixture->publish(metadata: ['dist' => ['type' => 'zip', 'url' => 'file:///nonexistent/dist.zip', 'reference' => $fixture->sha()]]));

        self::assertSame('NOT PASS', $report['integrity']);
        self::assertArrayNotHasKey('content', $report, 'Nothing was accepted from the source.');
    }

    /** Composer can fall back to the source (`source-fallback`), so the mode is read from what was installed. */
    public function testAnInstallationFromSourceIsRefusedEvenWhenADistArchiveIsOffered(): void
    {
        $fixture = self::$sound;
        $path = (string) getenv('PATH');
        $composer = trim((string) shell_exec('command -v composer'));
        ReleaseFixture::put($fixture->directory . '/bin/composer', "#!/bin/sh\nfor argument; do\n  shift\n  [ \"\$argument\" = --prefer-dist ] && argument=--prefer-source\n  set -- \"\$@\" \"\$argument\"\ndone\nexec " . escapeshellarg($composer) . " \"\$@\"\n");
        chmod($fixture->directory . '/bin/composer', 0o755);
        $channel = $fixture->publish();
        putenv('PATH=' . $fixture->directory . '/bin:' . $path);

        try {
            $report = self::verify($fixture, $channel);
        } finally {
            putenv('PATH=' . $path);
        }

        self::assertNotPass('channel', 'did not install the version from its dist archive', $report);
        self::assertIsArray($report['installed']);
        self::assertSame('source', $report['installed']['mode']);
    }

    public function testAVersionTheChannelDoesNotHaveIsNotVerified(): void
    {
        $fixture = self::$sound;

        self::assertNotPass('undetermined', '`composer update` failed', self::verify($fixture, $fixture->publish(metadata: ['version' => 'v0.9.0'])));
    }

    /** The channel is right here: the defect was already in what was qualified, so only a new version can correct it. */
    public function testADefectInTheQualifiedFilesThemselvesIsAFaultOfTheContent(): void
    {
        $fixture = $this->release(['SECURITY.md' => "# Security\n"]);
        $evidence = str_replace('"FAIL"', '"PASS"', self::evidence($fixture));
        $evidence = (string) preg_replace('/"problems":\[[^\]]+\]/', '"problems":[]', $evidence);

        self::assertNotPass('content', 'SECURITY.md has the line', self::verify($fixture, $fixture->publish(), $evidence));
    }

    /** @return array<string, array{callable(string): string, string}> */
    public static function otherEvidence(): array
    {
        return [
            'for another target' => [static fn(string $json): string => str_replace('"target":"1.0.0-rc.1"', '"target":"1.0.0-rc.2"', $json), 'does not say `target`'],
            'for another commit' => [static fn(string $json): string => (string) preg_replace('/"sha":"[0-9a-f]{40}"/', '"sha":"' . str_repeat('b', 40) . '"', $json), 'does not say `sha`'],
            'for another tree' => [static fn(string $json): string => (string) preg_replace('/"tree":"[0-9a-f]{40}"/', '"tree":"' . str_repeat('b', 40) . '"', $json), 'does not say `tree`'],
            'of a failed verification' => [static fn(string $json): string => str_replace('"mechanical":"PASS"', '"mechanical":"FAIL"', $json), 'does not say `mechanical`'],
            'with a failed obligation' => [static fn(string $json): string => str_replace('"RP-DIST":{"status":"PASS"', '"RP-DIST":{"status":"FAIL"', $json), 'no pass for RP-DIST'],
            'without an obligation' => [static fn(string $json): string => str_replace('"RP-FILES"', '"RP-OTHER"', $json), 'no pass for RP-FILES'],
            'without the file hashes' => [static fn(string $json): string => str_replace('"git":{"sha256"', '"other":{"sha256"', $json), 'no file hashes'],
            'that is not JSON' => [static fn(string $json): string => 'PASS', 'not a JSON object'],
        ];
    }

    /** @param callable(string): string $change */
    #[DataProvider('otherEvidence')]
    public function testEvidenceThatIsNotACompletePassForThisReleaseStopsTheVerification(callable $change, string $problem): void
    {
        $fixture = self::$sound;
        $evidence = self::$soundEvidence;
        $changed = $change($evidence);
        self::assertNotSame($evidence, $changed);

        $report = self::verify($fixture, 'file:///nonexistent', $changed);

        self::assertNotPass('undetermined', $problem, $report);
        self::assertArrayNotHasKey('resolved', $report);
    }

    public function testAnEvidenceFileWithAnotherHashThanTheAcceptedOneIsRefused(): void
    {
        $fixture = self::$sound;

        self::assertNotPass('undetermined', 'does not have the accepted SHA-256', self::verify($fixture, 'file:///nonexistent', null, hash('sha256', 'accepted')));
    }

    public function testATagThatIsNotAtTheQualifiedCommitStopsTheVerification(): void
    {
        $fixture = $this->release();
        $evidence = self::evidence($fixture);
        $fixture->commit();
        self::assertNotPass('undetermined', 'is not at the qualified commit', self::verify($fixture, 'file:///nonexistent', $evidence));

        $fixture->git('tag', '-d', 'v' . ReleaseFixture::TARGET);
        self::assertNotPass('undetermined', 'no such tag', self::verify($fixture, 'file:///nonexistent', $evidence));
    }

    /** The channel lacks the package. A repository configured on this machine has it, and must not be asked. */
    public function testTheComposerSettingsOfTheMachineAreNotUsed(): void
    {
        $fixture = self::$sound;
        ReleaseFixture::put($fixture->directory . '/empty/packages.json', '{"packages":[]}');
        $configured = $fixture->publish();
        ReleaseFixture::put($fixture->directory . '/home/config.json', json_encode(['repositories' => [['type' => 'composer', 'url' => $configured]]], JSON_THROW_ON_ERROR));
        $previous = getenv('COMPOSER_HOME');
        putenv('COMPOSER_HOME=' . $fixture->directory . '/home');

        try {
            $report = self::verify($fixture, 'file://' . $fixture->directory . '/empty');
        } finally {
            putenv($previous === false ? 'COMPOSER_HOME' : 'COMPOSER_HOME=' . $previous);
        }

        self::assertNotPass('undetermined', '`composer update` failed', $report);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function options(array $values): array
    {
        $options = [];

        foreach ($values as $name => $value) {
            self::assertIsString($value);
            $options[] = '--' . $name . '=' . $value;
        }

        return $options;
    }

    public function testTheCommandAcceptsOnlyCompleteArgumentsAndAPlainHttpsChannel(): void
    {
        $fixture = $this->release();
        ReleaseFixture::put($fixture->directory . '/evidence.json', "{}\n");
        $arguments = [
            'target' => ReleaseFixture::TARGET,
            'sha' => $fixture->sha(),
            'channel' => 'https://example.invalid',
            'evidence' => $fixture->directory . '/evidence.json',
            'evidence-sha256' => str_repeat('0', 64),
            'report' => $fixture->directory . '/report.json',
        ];
        $run = static fn(array $values): array => $fixture->command('verify-published-artifact.php', ...self::options($values));

        foreach ([['target' => '^1.0'], ['sha' => 'main'], ['channel' => 'http://example.invalid'], ['channel' => 'file:///tmp'], ['channel' => 'https://user:secret@example.invalid'], ['channel' => 'https://example.invalid/?token=1'], ['evidence' => '/nonexistent'], ['evidence-sha256' => 'x']] as $change) {
            self::assertSame(64, $run([...$arguments, ...$change])['status'], (string) json_encode($change));
        }

        self::assertSame(64, $run(array_slice($arguments, 0, 5))['status']);
        self::assertFileDoesNotExist($arguments['report']);

        $result = $run($arguments);
        self::assertSame(1, $result['status'], 'Complete arguments with evidence that is not the accepted one.');
        self::assertStringContainsString('Publication integrity: NOT PASS', $result['stdout']);
        self::assertStringContainsString('accepted SHA-256', (string) file_get_contents($arguments['report']));
        self::assertSame(['.', '..'], scandir($fixture->directory . '/tmp'), 'The temporary directory is removed.');
        self::assertSame(64, $run($arguments)['status'], 'A report is never replaced.');
    }
}
