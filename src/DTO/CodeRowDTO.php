<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use DateTimeImmutable;
use Maatify\Verification\Enum\CodeKindEnum;

/**
 * One `maa_verification_codes` row: the stored proof of one issued code or, for a flow prepared without a code, random
 * bytes that belong to no code. The fingerprint of an issued code is its raw 32-byte HMAC. Either way the value is a
 * secret (never the code itself, never in JSON, `var_dump` or logs); `keyVersion` names the current master key version
 * when the row was written. The JSON shows every field except `fingerprint`.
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
