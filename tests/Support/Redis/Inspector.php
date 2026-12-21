<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use DateTimeZone;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Test-side diagnostics over the key layout of the cache adapter (never shipped): the raw generation, the raw
 * entry and its generation, and an entry payload written by hand. Reading Redis directly is how a test proves what
 * the adapter left behind.
 */
final readonly class Inspector
{
    public function __construct(private RespClient $client, private string $prefix) {}

    public function currentGeneration(ActorKey $actor): ?string
    {
        $value = $this->client->command('GET', $this->prefix . 'g:' . $actor->canonical());

        return is_string($value) ? $value : null;
    }

    public function entryGeneration(ActorKey $actor, VerificationPurpose $purpose): ?string
    {
        $raw = $this->client->command('GET', $this->prefix . 'e:' . $actor->canonical() . ':' . $purpose->value);

        if (!is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) && is_string($decoded['g'] ?? null) ? $decoded['g'] : null;
    }

    /** The payload the adapter stores for an entry, byte for byte. */
    public static function payload(string $generation, FlowViewDTO $view): string
    {
        $utc = new DateTimeZone('UTC');

        return json_encode([
            'g' => $generation,
            'l' => array_map(
                static fn(LiveFlowDTO $flow): array => [$flow->flowId->value, $flow->expiresAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u'), $flow->flowAttemptsRemaining],
                $view->liveFlows,
            ),
            'x' => $view->exhausted,
            'n' => $view->nextStartAllowedAt?->setTimezone($utc)->format('Y-m-d\TH:i:s.u'),
        ], JSON_THROW_ON_ERROR);
    }
}
