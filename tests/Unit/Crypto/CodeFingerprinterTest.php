<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Crypto;

use Maatify\Verification\Service\CodeFingerprinter;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;

/**
 * The fingerprint contract (design 3.9): frame layout, field binding, key derivation and key failures.
 */
final class CodeFingerprinterTest extends TestCase
{
    private function actor(string $type = 'customer', string $id = '42'): ActorKey
    {
        return new ActorKey(new ActorType($type), $id);
    }

    private function purpose(string $value = 'email_verification'): VerificationPurpose
    {
        return new VerificationPurpose($value);
    }

    public function testTheFrameIsLengthPrefixedBigEndianWithNoSeparator(): void
    {
        self::assertSame("\x00\x00\x00\x02ab\x00\x00\x00\x00\x00\x00\x00\x01c", CodeFingerprinter::frame('ab', '', 'c'));
    }

    public function testAmbiguousSplitsOfTheSameBytesGiveDifferentFrames(): void
    {
        self::assertNotSame(CodeFingerprinter::frame('ab', 'c'), CodeFingerprinter::frame('a', 'bc'));
        self::assertNotSame(CodeFingerprinter::frame('abc'), CodeFingerprinter::frame('ab', 'c'));
    }

    public function testTheFingerprintIs32RawBytesAndIsDeterministic(): void
    {
        $fingerprinter = new CodeFingerprinter(StaticKeys::single());

        $first = $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Otp, 1, '123456');
        $second = $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Otp, 1, '123456');

        self::assertSame(32, strlen($first));
        self::assertSame($first, $second);
    }

    /**
     * Every field the design binds must change the fingerprint when changed alone.
     */
    public function testEachBoundFieldChangesTheFingerprint(): void
    {
        $keys = new StaticKeys([1 => str_repeat('a', 32), 2 => str_repeat('b', 32)], 1);
        $fingerprinter = new CodeFingerprinter($keys);
        $base = $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Otp, 1, '123456');

        $variants = [
            'actor type' => $fingerprinter->fingerprint($this->actor('operator'), $this->purpose(), 7, CodeKindEnum::Otp, 1, '123456'),
            'actor id' => $fingerprinter->fingerprint($this->actor('customer', '43'), $this->purpose(), 7, CodeKindEnum::Otp, 1, '123456'),
            'purpose' => $fingerprinter->fingerprint($this->actor(), $this->purpose('password_reset'), 7, CodeKindEnum::Otp, 1, '123456'),
            'flow id' => $fingerprinter->fingerprint($this->actor(), $this->purpose(), 8, CodeKindEnum::Otp, 1, '123456'),
            'kind' => $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Token, 1, '123456'),
            'key version' => $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Otp, 2, '123456'),
            'code' => $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Otp, 1, '123457'),
        ];

        foreach ($variants as $field => $fingerprint) {
            self::assertNotSame($base, $fingerprint, 'Changing the ' . $field . ' must change the fingerprint.');
        }
    }

    /**
     * `("ab","c")` and `("a","bc")` as actor type and id are two different actors; a separator-based frame would
     * merge them.
     */
    public function testAdjacentFieldsCannotBeShiftedIntoEachOther(): void
    {
        $fingerprinter = new CodeFingerprinter(StaticKeys::single());

        self::assertNotSame(
            $fingerprinter->fingerprint($this->actor('ab', 'c'), $this->purpose(), 1, CodeKindEnum::Otp, 1, '1'),
            $fingerprinter->fingerprint($this->actor('a', 'bc'), $this->purpose(), 1, CodeKindEnum::Otp, 1, '1'),
        );
    }

    public function testADifferentKeyGivesADifferentFingerprint(): void
    {
        $one = new CodeFingerprinter(new StaticKeys([1 => str_repeat('a', 32)], 1));
        $other = new CodeFingerprinter(new StaticKeys([1 => str_repeat('b', 32)], 1));

        self::assertNotSame(
            $one->fingerprint($this->actor(), $this->purpose(), 1, CodeKindEnum::Otp, 1, '1'),
            $other->fingerprint($this->actor(), $this->purpose(), 1, CodeKindEnum::Otp, 1, '1'),
        );
    }

    public function testTheMasterKeyIsNeverTheFingerprintKey(): void
    {
        $master = str_repeat('m', 32);
        $fingerprinter = new CodeFingerprinter(new StaticKeys([1 => $master], 1));
        $frame = CodeFingerprinter::frame(
            CodeFingerprinter::TAG,
            'customer',
            '42',
            'email_verification',
            '7',
            'otp',
            '1',
            '123456',
        );

        self::assertNotSame(
            hash_hmac('sha256', $frame, $master, true),
            $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Otp, 1, '123456'),
            'The fingerprint must use the HKDF-derived sub-key, not the master key.',
        );
    }

    public function testTheDerivedKeyFollowsTheDocumentedHkdfInfo(): void
    {
        $master = str_repeat('m', 32);
        $fingerprinter = new CodeFingerprinter(new StaticKeys([3 => $master], 3));
        $derived = hash_hkdf('sha256', $master, 32, CodeFingerprinter::frame(CodeFingerprinter::TAG, 'token', '3'));
        $frame = CodeFingerprinter::frame(CodeFingerprinter::TAG, 'customer', '42', 'email_verification', '7', 'token', '3', 'abc');

        self::assertSame(
            hash_hmac('sha256', $frame, $derived, true),
            $fingerprinter->fingerprint($this->actor(), $this->purpose(), 7, CodeKindEnum::Token, 3, 'abc'),
        );
    }

    public function testAKeyShorterThanTheMinimumIsRefused(): void
    {
        $fingerprinter = new CodeFingerprinter(new StaticKeys([1 => str_repeat('k', 31)], 1));

        try {
            $fingerprinter->fingerprint($this->actor(), $this->purpose(), 1, CodeKindEnum::Otp, 1, '1');
            self::fail('A short key must be refused.');
        } catch (VerificationKeyUnavailableException $exception) {
            self::assertFalse($exception->isRetryable(), 'A key that is invalid as configured is not fixed by a rerun.');
        }
    }

    public function testAnUnavailableKeyVersionIsRefusedWithoutLeakingAnythingFromTheProvider(): void
    {
        $fingerprinter = new CodeFingerprinter(StaticKeys::single());

        try {
            $fingerprinter->fingerprint($this->actor(), $this->purpose(), 1, CodeKindEnum::Otp, 9, 'secret-code');
            self::fail('A missing key version must be refused.');
        } catch (VerificationKeyUnavailableException $exception) {
            self::assertNull($exception->getPrevious(), 'The provider failure must not be chained.');
            self::assertStringNotContainsString('secret-code', $exception->getMessage());
        }
    }

    public function testAnInvalidCurrentVersionIsRefused(): void
    {
        foreach ([0, -1, 65536, PHP_INT_MAX] as $version) {
            try {
                (new CodeFingerprinter(new StaticKeys([$version => str_repeat('k', 32)], $version)))->currentKeyVersion();
                self::fail('An invalid current version must be refused: ' . $version);
            } catch (VerificationKeyUnavailableException $exception) {
                self::assertFalse($exception->isRetryable(), 'A configuration fault, not a temporary one: ' . $version);
                self::assertStringNotContainsString('kkkk', $exception->getMessage());
            }
        }

        self::assertSame(65535, (new CodeFingerprinter(new StaticKeys([65535 => str_repeat('k', 32)], 65535)))->currentKeyVersion(), 'The largest stored version.');
    }
}
