<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;

/** The package manifest follows the Composer Package Standard where that standard is checkable. */
final class ComposerManifestTest extends TestCase
{
    private const array CANONICAL_ORDER = [
        'name', 'description', 'keywords', 'homepage', 'readme', 'type', 'license', 'authors', 'support', 'funding',
        'autoload', 'autoload-dev', 'require', 'require-dev', 'conflict', 'provide', 'replace', 'suggest', 'bin',
        'scripts', 'config', 'extra', 'archive', 'minimum-stability', 'prefer-stable', 'abandoned',
    ];

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);

        /** @var array<string, mixed> $manifest */
        return $manifest;
    }

    /** @return array<string, mixed> */
    private static function section(string $name): array
    {
        $section = self::manifest()[$name] ?? null;
        self::assertIsArray($section, $name);

        /** @var array<string, mixed> $section */
        return $section;
    }

    public function testTheTopLevelKeysFollowTheCanonicalOrder(): void
    {
        $present = array_keys(self::manifest());
        $expected = array_values(array_intersect(self::CANONICAL_ORDER, $present));

        self::assertSame($expected, $present);
    }

    public function testTheDescriptionIsOneConciseSentenceWithoutStatusWording(): void
    {
        $description = self::manifest()['description'] ?? null;
        self::assertIsString($description);

        self::assertLessThanOrEqual(200, strlen($description), 'A concise description.');
        self::assertSame(1, preg_match('/\A[^.]+\.\z/', $description), 'Exactly one sentence, ending in one full stop.');
        self::assertDoesNotMatchRegularExpression('/staged|unreleased|experimental|work in progress|coming soon/i', $description);
        self::assertStringContainsString('MariaDB', $description);
        self::assertStringContainsString('Redis', $description);
    }

    public function testTheKeywordsAreKebabCaseUniqueAndEndWithTheEcosystemIdentity(): void
    {
        $declared = self::manifest()['keywords'] ?? null;
        self::assertIsArray($declared);
        $keywords = [];

        foreach ($declared as $keyword) {
            self::assertIsString($keyword);
            self::assertMatchesRegularExpression('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $keyword);
            $keywords[] = $keyword;
        }

        self::assertGreaterThanOrEqual(6, count($keywords));
        self::assertLessThanOrEqual(15, count($keywords));
        self::assertSame($keywords, array_values(array_unique($keywords)));

        self::assertSame(['php', 'maatify'], array_slice($keywords, -2), 'PHP ecosystem identity, then Maatify identity, last.');
        self::assertLessThan(array_search('php', $keywords, true), array_search('pdo', $keywords, true), 'Infrastructure terms come before the ecosystem identity.');
    }

    public function testTheSecurityPolicyIsAnAbsoluteUrlInTheRepository(): void
    {
        $security = self::section('support')['security'] ?? null;

        self::assertSame('https://github.com/Maatify-ltd/php-verification/security/policy', $security);
    }

    public function testTheRedisExtensionIsADevelopmentRequirementAndOnlyASuggestionForConsumers(): void
    {
        self::assertSame('*', self::section('require-dev')['ext-redis'] ?? null);
        self::assertArrayNotHasKey('ext-redis', self::section('require'));
        self::assertArrayHasKey('ext-redis', self::section('suggest'));
    }

    public function testTheDocumentationSeparatesTheRedisDevelopmentRequirementsFromTheConsumerOnes(): void
    {
        $development = self::section('require-dev');
        self::assertArrayHasKey('ext-redis', $development);
        self::assertArrayHasKey('predis/predis', $development);

        $root = dirname(__DIR__, 3);
        $reference = (string) file_get_contents($root . '/VERIFICATION_PACKAGE_REFERENCE.md');
        $readme = (string) file_get_contents($root . '/README.md');

        self::assertStringContainsString("`require-dev` lists both `predis/predis` and `ext-redis`", $reference);
        self::assertStringContainsString('does not make either a requirement of a consumer', $reference);
        self::assertStringContainsString('in `require-dev` to test the layer, which is a development requirement only', $readme);
        self::assertStringContainsString('the package does not require either', $readme);
    }

    public function testTheProcessTimeoutIsBoundedAndItsValueIsTheDocumentedOne(): void
    {
        $timeout = self::section('config')['process-timeout'] ?? null;
        self::assertIsInt($timeout);
        self::assertLessThanOrEqual(900, $timeout, 'The timeout must not be inflated to hide a hanging command.');

        $contributing = (string) file_get_contents(dirname(__DIR__, 3) . '/CONTRIBUTING.md');
        self::assertStringContainsString('`config.process-timeout` is ' . $timeout . ' seconds', $contributing);
    }

    public function testTheDependencyFloorsAreTheOnesVerifiedOnTheLowestResolution(): void
    {
        $require = self::section('require');

        self::assertSame('^1.1', $require['maatify/php-persistence'] ?? null, 'php-persistence 1.0.0 needs PHP 8.4.27 and cannot resolve on the 8.4.0 platform.');
        self::assertSame('^1.0', $require['maatify/exceptions'] ?? null);
        self::assertSame('^1.0', $require['maatify/shared-common'] ?? null);
    }
}
