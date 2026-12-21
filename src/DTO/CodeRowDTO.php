<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;
use Maatify\Verification\Enum\CodeKindEnum;

/**
 * One `verification_codes` row. The fingerprint is the raw 32-byte HMAC; it is never the code itself.
 *
 * @internal
 */
final readonly class CodeRowDTO implements JsonSerializable
{
    public function __construct(
        public int $id,
        public int $flowId,
        #[\SensitiveParameter]
        public string $fingerprint,
        public CodeKindEnum $kind,
        public int $keyVersion,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'flowId' => $this->flowId, 'fingerprint' => '[redacted]', 'kind' => $this->kind];
    }

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'flowId' => $this->flowId,
            'kind' => $this->kind,
            'keyVersion' => $this->keyVersion,
            'createdAt' => $this->createdAt,
            'expiresAt' => $this->expiresAt,
        ];
    }
}
