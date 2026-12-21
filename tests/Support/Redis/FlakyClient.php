<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;

/**
 * Delegates to a real client, but fails every call while `$down` is true, and counts the calls it was asked to make
 * (`$attempts`) and the ones that reached the server (`$delivered`): a test proves an outage fails an operation
 * once, never replays it, and that the layer works again as soon as the client does.
 */
final class FlakyClient implements ScriptClientInterface
{
    public bool $down = false;
    public int $attempts = 0;
    public int $delivered = 0;

    /** @var (\Closure(string, list<string>): bool)|null Fails just the calls it answers true for (one operation mid-flow). */
    public ?\Closure $failWhen = null;

    public function __construct(private readonly ScriptClientInterface $inner) {}

    public function eval(string $script, array $keys, array $arguments): int|string|array|null
    {
        ++$this->attempts;

        if ($this->down || ($this->failWhen !== null && ($this->failWhen)($script, $keys))) {
            throw VerificationInfrastructureException::permanent('The Redis connection is down.');
        }

        ++$this->delivered;

        return $this->inner->eval($script, $keys, $arguments);
    }
}
