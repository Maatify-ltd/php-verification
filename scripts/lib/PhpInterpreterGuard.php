<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling;

/**
 * Decides whether a PHP interpreter may run the package checks (CI_WORKFLOW_STANDARD 7.1).
 *
 * It accepts a Stable release inside the technical range of `composer.json` (`^8.4`) and, when a minor is requested,
 * only a release of that minor. It fails closed on a prerelease, a version it cannot determine, a `PHP_VERSION` that
 * disagrees with `PHP_VERSION_ID`, and an invalid requested minor.
 *
 * The recorded patch identifies the interpreter that was tested. It is compatibility evidence and not a security
 * condition: the project that runs PHP owns its interpreter security policy.
 *
 * Performs no network access and requires no Composer autoloader.
 */
final class PhpInterpreterGuard
{
    /** The only major release inside the technical range of `composer.json` (`^8.4`). */
    private const TECHNICAL_MAJOR = 8;

    /** The lowest minor release of that range. */
    private const TECHNICAL_MINIMUM_MINOR = 4;

    /**
     * @return array{ok: bool, lines: list<string>, error: ?string}
     */
    public function evaluate(string $phpVersion, int $phpVersionId, ?string $requestedMinor = null): array
    {
        $lines = [sprintf('Installed PHP %s (PHP_VERSION_ID %d)', $phpVersion, $phpVersionId)];

        if ($requestedMinor !== null && preg_match('/^\d+\.\d+$/D', $requestedMinor) !== 1) {
            return $this->fail($lines, sprintf('The requested PHP minor "%s" is not of the form 8.4.', $requestedMinor));
        }

        if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/D', $phpVersion, $match) !== 1) {
            return $this->fail($lines, sprintf('PHP version "%s" is not a Stable release version.', $phpVersion));
        }

        $major = (int) $match[1];
        $minor = (int) $match[2];
        $expectedVersionId = ($major * 10000) + ($minor * 100) + (int) $match[3];

        if ($expectedVersionId !== $phpVersionId) {
            return $this->fail($lines, sprintf(
                'PHP_VERSION "%s" (expected ID %d) does not match PHP_VERSION_ID %d.',
                $phpVersion,
                $expectedVersionId,
                $phpVersionId,
            ));
        }

        if ($major !== self::TECHNICAL_MAJOR || $minor < self::TECHNICAL_MINIMUM_MINOR) {
            return $this->fail($lines, sprintf('PHP %s is outside the technical range of the package (^8.4).', $phpVersion));
        }

        $installedMinor = $major . '.' . $minor;
        if ($requestedMinor !== null && $requestedMinor !== $installedMinor) {
            return $this->fail($lines, sprintf(
                'PHP %s is not a release of the requested minor %s.',
                $phpVersion,
                $requestedMinor,
            ));
        }

        $lines[] = sprintf('Outcome: PASS (Stable release of PHP %s).', $installedMinor);

        return ['ok' => true, 'lines' => $lines, 'error' => null];
    }

    /**
     * @param list<string> $lines The report so far; the failed outcome is added as its last line.
     * @param string $error Why the interpreter is refused.
     *
     * @return array{ok: false, lines: list<string>, error: string}
     */
    private function fail(array $lines, string $error): array
    {
        $lines[] = 'Outcome: FAIL (' . $error . ')';

        return ['ok' => false, 'lines' => $lines, 'error' => $error];
    }
}
