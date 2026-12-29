<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling\Release;

use InvalidArgumentException;

/** The exact version a release is prepared for: a Stable version (`1.0.0`) or a release candidate (`1.0.0-rc.1`). */
final readonly class ReleaseTarget
{
    public const string PACKAGE = 'maatify/php-verification';

    private function __construct(public string $version) {}

    /** @throws InvalidArgumentException When the text is a range, a tag name, or any other kind of version. */
    public static function parse(string $version): self
    {
        if (preg_match('/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-rc\.[1-9]\d*)?\z/', $version) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not an exact Stable or release-candidate version, such as 1.0.0 or 1.0.0-rc.1.', $version));
        }

        return new self($version);
    }

    public function lifecycle(): string
    {
        return str_contains($this->version, '-rc.') ? 'Release Candidate' : 'Stable';
    }

    public function tag(): string
    {
        return 'v' . $this->version;
    }

    /** Whether a version that Composer reports is this one; Composer keeps the `v` of the tag. */
    public function isVersion(mixed $reported): bool
    {
        return $reported === $this->version || $reported === $this->tag();
    }
}
