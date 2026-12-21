<?php

declare(strict_types=1);

namespace Maatify\Verification\DTO;

use JsonSerializable;
use Maatify\Verification\ValueObject\IssuedCode;

/**
 * `issue` started a flow and issued its code.
 */
final readonly class IssuedDTO implements IssueOutcomeInterface, JsonSerializable
{
    /**
     * @param IssuedCode $code The issued code, to be delivered by the host.
     */
    public function __construct(public IssuedCode $code) {}

    /**
     * The public, safe representation: exactly these fields and nothing else (no secret, fingerprint or token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'code' => $this->code,
        ];
    }
}
