<?php

declare(strict_types=1);

namespace Maatify\Verification\Enum;

/**
 * The kind of secret a flow issues. The kind is bound into the code fingerprint.
 */
enum CodeKindEnum: string
{
    /** A short numeric code generated with `random_int`. */
    case Otp = 'otp';

    /** A high-entropy token generated with `random_bytes`. */
    case Token = 'token';
}
