<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Contract\HashKeyProviderInterface;

/**
 * A key provider with fixed master keys per version, for tests. A missing version throws, like an unavailable key.
 */
final class StaticKeys implements HashKeyProviderInterface
{
    /**
     * @param array<int, string> $keys Master keys by version.
     */
    public function __construct(private array $keys, private int $current) {}

    public static function single(): self
    {
        return new self([1 => str_repeat('k', 32)], 1);
    }

    public function currentKeyVersion(): int
    {
        return $this->current;
    }

    public function masterKey(int $keyVersion): string
    {
        return $this->keys[$keyVersion] ?? throw VerificationKeyUnavailableException::invalid('No such key version.');
    }

    public function withCurrent(int $version): self
    {
        return new self($this->keys, $version);
    }
}
