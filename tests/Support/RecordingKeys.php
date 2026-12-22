<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\Verification\Contract\HashKeyProviderInterface;

/** A key provider that records every request made to it, in order, before passing it on. */
final class RecordingKeys implements HashKeyProviderInterface
{
    /** @var list<string> */
    public array $requests = [];

    public function __construct(private readonly HashKeyProviderInterface $inner) {}

    public function currentKeyVersion(): int
    {
        $this->requests[] = 'current';

        return $this->inner->currentKeyVersion();
    }

    public function masterKey(int $keyVersion): string
    {
        $this->requests[] = 'key ' . $keyVersion;

        return $this->inner->masterKey($keyVersion);
    }
}
