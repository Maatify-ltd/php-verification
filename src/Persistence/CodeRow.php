<?php

declare(strict_types=1);

namespace Maatify\Verification\Persistence;

use DateTimeImmutable;
use Maatify\Verification\Enum\CodeKind;

/**
 * One `verification_codes` row. The fingerprint is the raw 32-byte HMAC; it is never the code itself.
 *
 * @internal
 */
final readonly class CodeRow
{
    public function __construct(
        public int $id,
        public int $flowId,
        #[\SensitiveParameter]
        public string $fingerprint,
        public CodeKind $kind,
        public int $keyVersion,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'flowId' => $this->flowId, 'fingerprint' => '[redacted]', 'kind' => $this->kind];
    }
}
