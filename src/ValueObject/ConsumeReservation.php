<?php

declare(strict_types=1);

namespace Maatify\Verification\ValueObject;

use JsonSerializable;
use Maatify\Verification\Exception\UnsupportedOperationException;
use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use Maatify\Verification\ValueObject\FlowId;
use SensitiveParameter;

/**
 * The receipt of a successful `verify` under `ConsumeModeEnum::TransactionalConsume`: the flow is `consuming`.
 *
 * It authorizes exactly one `finalizeConsumption` inside the consumer's transaction or one `releaseConsumption`
 * after a confirmed rollback, and only until `consumeUntil`. The token is a secret proof of the reservation, kept
 * out of `var_dump`, `print_r`, JSON and serialization. `var_export` and an `(array)` cast read raw properties and
 * are not covered, so the object must not be exported or logged.
 */
final readonly class ConsumeReservation implements JsonSerializable
{
    /**
     * @param FlowId $flowId The reserved flow.
     * @param string $token Secret proof of this reservation; never empty.
     * @param DateTimeImmutable $consumeUntil End of the bounded reservation; after it the flow ends unconfirmed.
     *
     * @throws InvalidValueException When the token is empty.
     */
    public function __construct(
        public FlowId $flowId,
        #[SensitiveParameter]
        private string $token,
        public DateTimeImmutable $consumeUntil,
    ) {
        if ($token === '') {
            throw new InvalidValueException('A consume reservation needs a non-empty token.');
        }
    }

    /**
     * Returns the reservation token for the operations that act on this reservation.
     */
    public function token(): string
    {
        return $this->token;
    }

    /**
     * @return array<string, mixed> The debug view, with the token redacted.
     */
    public function __debugInfo(): array
    {
        return [
            'flowId' => $this->flowId,
            'token' => '[redacted]',
            'consumeUntil' => $this->consumeUntil,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws UnsupportedOperationException Always: a reservation token must not be serialized.
     */
    public function __serialize(): array
    {
        throw new UnsupportedOperationException('A consume reservation must not be serialized.');
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws UnsupportedOperationException Always.
     */
    public function __unserialize(array $data): void
    {
        throw new UnsupportedOperationException('A consume reservation must not be unserialized.');
    }

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'flowId' => $this->flowId,
            'consumeUntil' => $this->consumeUntil,
        ];
    }
}
