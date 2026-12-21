<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Crypto;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Crypto\CodeGenerator;
use Maatify\Verification\Enum\CodeKind;
use PHPUnit\Framework\TestCase;

/**
 * Code generation: kinds, lengths, alphabet and the refusal of out-of-range lengths.
 */
final class CodeGeneratorTest extends TestCase
{
    public function testAnOtpHasExactlyTheRequestedDigitsIncludingLeadingZeros(): void
    {
        $sawLeadingZero = false;

        for ($i = 0; $i < 400; ++$i) {
            $code = CodeGenerator::generate(CodeKind::Otp, 4);
            self::assertMatchesRegularExpression('/\A\d{4}\z/', $code);
            $sawLeadingZero = $sawLeadingZero || $code[0] === '0';
        }

        self::assertTrue($sawLeadingZero, 'Leading zeros must be kept: 400 four-digit draws all started non-zero.');
    }

    public function testAnOtpCoversTheWholeRangeOfItsLength(): void
    {
        $seen = [];

        for ($i = 0; $i < 3000; ++$i) {
            $seen[(int) CodeGenerator::generate(CodeKind::Otp, 1)] = true;
        }

        self::assertCount(10, $seen, 'Every digit must be reachable.');
    }

    public function testATokenIsUnpaddedBase64UrlOfTheRequestedByteLength(): void
    {
        foreach ([16, 17, 32, 64] as $bytes) {
            $token = CodeGenerator::generate(CodeKind::Token, $bytes);

            self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $token);
            self::assertSame($bytes, strlen((string) base64_decode(strtr($token, '-_', '+/') . str_repeat('=', (4 - strlen($token) % 4) % 4), true)));
        }
    }

    public function testTwoTokensDiffer(): void
    {
        self::assertNotSame(
            CodeGenerator::generate(CodeKind::Token, 32),
            CodeGenerator::generate(CodeKind::Token, 32),
        );
    }

    public function testOutOfRangeLengthsAreRefused(): void
    {
        foreach ([[CodeKind::Otp, 0], [CodeKind::Otp, 19], [CodeKind::Token, 0]] as [$kind, $length]) {
            $refused = false;

            try {
                CodeGenerator::generate($kind, $length);
            } catch (InvalidValueException) {
                $refused = true;
            }

            self::assertTrue($refused, 'Length ' . $length . ' must be refused.');
        }
    }
}
