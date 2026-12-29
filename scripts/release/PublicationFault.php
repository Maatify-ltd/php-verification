<?php

declare(strict_types=1);

namespace Maatify\Verification\Tooling\Release;

use RuntimeException;

/** Why a published version is not verified, and where the fault is. */
final class PublicationFault extends RuntimeException
{
    private function __construct(public readonly string $cause, string $message)
    {
        parent::__construct($message);
    }

    /** The channel serves something other than the qualified content: correct the channel and verify again. */
    public static function channel(string $message): self
    {
        return new self('channel', $message);
    }

    /** The channel serves the qualified content, and that content is defective: it takes a new version. */
    public static function content(string $message): self
    {
        return new self('content', $message);
    }

    /** The check could not tell; the Lead finds the cause. */
    public static function undetermined(string $message): self
    {
        return new self('undetermined', $message);
    }
}
