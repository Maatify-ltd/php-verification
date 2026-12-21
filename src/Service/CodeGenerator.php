<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Enum\CodeKindEnum;

/**
 * Generates raw codes from the platform's cryptographically secure source only.
 *
 * An OTP is `$length` decimal digits drawn uniformly with `random_int` (leading zeros kept). A token is
 * `$length` random bytes from `random_bytes`, encoded as unpadded base64url. There is no fallback source: if the
 * secure source fails, PHP throws and the issue fails, which is the safe outcome.
 *
 * @internal
 */
final class CodeGenerator
{
    private function __construct() {}

    /**
     * @param int $length Digits of an OTP (1 to 18) or bytes of a token (at least 1) before encoding.
     *
     * @throws InvalidValueException When `$length` is outside the range of the kind; a policy validated at construction
     *                        never produces one.
     */
    public static function generate(CodeKindEnum $kind, int $length): string
    {
        return match ($kind) {
            CodeKindEnum::Otp => self::otp($length),
            CodeKindEnum::Token => self::token($length),
        };
    }

    private static function otp(int $digits): string
    {
        if ($digits < 1 || $digits > 18) {
            throw new InvalidValueException('An OTP has between 1 and 18 digits.');
        }

        return str_pad((string) random_int(0, (10 ** $digits) - 1), $digits, '0', STR_PAD_LEFT);
    }

    private static function token(int $bytes): string
    {
        if ($bytes < 1) {
            throw new InvalidValueException('A token has at least one byte.');
        }

        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
