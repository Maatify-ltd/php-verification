<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

use Maatify\Verification\Contract\HashKeyProviderInterface;
use RuntimeException;

/**
 * A key provider that stops at the first request for the current version, which a preparation makes while it holds
 * the scope lock: it signals `paused` in the given directory and waits (bounded) for the file `resume`.
 */
final class PausingKeys implements HashKeyProviderInterface
{
    private bool $paused = false;

    public function __construct(private readonly HashKeyProviderInterface $inner, private readonly string $directory) {}

    public function currentKeyVersion(): int
    {
        if (!$this->paused) {
            $this->paused = true;
            touch($this->directory . '/paused');
            $deadline = microtime(true) + 30;

            while (!is_file($this->directory . '/resume')) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('The paused preparation was never resumed.');
                }

                usleep(500);
            }
        }

        return $this->inner->currentKeyVersion();
    }

    public function masterKey(int $keyVersion): string
    {
        return $this->inner->masterKey($keyVersion);
    }
}
