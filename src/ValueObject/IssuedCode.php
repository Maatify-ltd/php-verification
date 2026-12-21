<?php

declare(strict_types=1);

namespace Maatify\Verification\ValueObject;

use JsonSerializable;
use Maatify\Verification\Exception\UnsupportedOperationException;
use Maatify\Verification\Exception\InvalidValueException;
use DateTimeImmutable;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\ValueObject\FlowId;
use SensitiveParameter;

/**
 * A freshly issued code, returned to the caller that issued it and to nobody else.
 *
 * The raw secret is delivered once, in the result of its issuance; the library never returns it again elsewhere.
 * The secret is reachable only through {@see self::reveal()} and the fingerprint
 * only through {@see self::fingerprint()}; the object is not `Stringable`, is not serializable, exposes only its
 * non-secret fields to `json_encode` and shows both as redacted in `var_dump` and `print_r`. `var_export` and an `(array)` cast read raw properties and are not covered by that, so the secret must not
 * be exported or logged. The identity (`flowId` and the fingerprint) is what `releaseIssuance` needs to target
 * exactly this issuance and no later one.
 */
final readonly class IssuedCode implements JsonSerializable
{
    /**
     * @param FlowId $flowId The flow the code belongs to.
     * @param string $code The raw secret; never empty.
     * @param CodeKindEnum $kind The kind of secret.
     * @param DateTimeImmutable $expiresAt When the code stops being valid, which is when its flow expires.
     * @param string $fingerprint Non-empty stored fingerprint of the code, identifying this issuance for release.
     *
     * @throws InvalidValueException When the code or the fingerprint is empty.
     */
    public function __construct(
        public FlowId $flowId,
        #[SensitiveParameter]
        private string $code,
        public CodeKindEnum $kind,
        public DateTimeImmutable $expiresAt,
        #[SensitiveParameter]
        private string $fingerprint,
    ) {
        if ($code === '' || $fingerprint === '') {
            throw new InvalidValueException('An issued code needs a non-empty secret and fingerprint.');
        }
    }

    /**
     * Returns the raw secret for delivery. Call it only where the code is handed to the channel. Every call on this
     * object returns the same value: reading it again does not consume the code, and whether the code can still be
     * used is decided by the database when it is verified.
     */
    public function reveal(): string
    {
        return $this->code;
    }

    /**
     * Returns the stored fingerprint that identifies this issuance, for `releaseIssuance`. It is derived with the
     * secret key, but is still kept out of debug output, JSON and serialization.
     */
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /**
     * @return array<string, mixed> The debug view, with the secret redacted.
     */
    public function __debugInfo(): array
    {
        return [
            'flowId' => $this->flowId,
            'code' => '[redacted]',
            'kind' => $this->kind,
            'expiresAt' => $this->expiresAt,
            'fingerprint' => '[redacted]',
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws UnsupportedOperationException Always: a raw secret must not be serialized.
     */
    public function __serialize(): array
    {
        throw new UnsupportedOperationException('An issued code must not be serialized.');
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws UnsupportedOperationException Always.
     */
    public function __unserialize(array $data): void
    {
        throw new UnsupportedOperationException('An issued code must not be unserialized.');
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
            'kind' => $this->kind,
            'expiresAt' => $this->expiresAt,
        ];
    }
}
