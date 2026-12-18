<?php

declare(strict_types=1);

namespace Maatify\Verification\Crypto;

use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Enum\CodeKind;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\VerificationPurpose;
use SensitiveParameter;
use Throwable;

/**
 * The fingerprint of a code: HMAC-SHA-256 over an unambiguous frame, under a key derived per kind and key version.
 *
 * Design 3.9. The frame is a list of fields, each prefixed by its length (4 bytes, big-endian), in this order: the
 * fixed tag, actor type, actor id, purpose, flow id, kind, key version, the code. No separator character exists,
 * so two different field lists can never produce the same frame. The master key is never used directly: a
 * sub-key is derived with HKDF-SHA-256 from the tag, the kind and the key version, so one key version yields
 * independent keys for OTPs and tokens. A fingerprint therefore binds the actor, the purpose, the flow, the kind
 * and the key version; whether an old flow still accepts a code is decided by the flow's state, not by this.
 *
 * A key that cannot be obtained, or is shorter than {@see HashKeyProviderInterface::MIN_KEY_BYTES}, is reported
 * as {@see VerificationKeyUnavailableException} with no key material and no cause attached.
 *
 * @internal
 */
final readonly class CodeFingerprinter
{
    /** The versioned domain separator, first field of every frame and part of the HKDF info. */
    public const string TAG = 'maatify/php-verification/hmac/v1';

    /** Bytes: the size of a fingerprint (HMAC-SHA-256) and of every derived key. */
    public const int LENGTH = 32;

    public function __construct(private HashKeyProviderInterface $keys) {}

    /**
     * @throws VerificationKeyUnavailableException
     */
    public function currentKeyVersion(): int
    {
        try {
            $version = $this->keys->currentKeyVersion();
        } catch (Throwable) {
            throw new VerificationKeyUnavailableException('The current fingerprint key version is unavailable.');
        }

        if ($version < 1) {
            throw new VerificationKeyUnavailableException('The current fingerprint key version is not valid.');
        }

        return $version;
    }

    /**
     * @return string The 32 raw bytes of the fingerprint.
     *
     * @throws VerificationKeyUnavailableException When the key of `$keyVersion` is unavailable or too short.
     */
    public function fingerprint(
        ActorKey $actor,
        VerificationPurpose $purpose,
        int $flowId,
        CodeKind $kind,
        int $keyVersion,
        #[SensitiveParameter]
        string $code,
    ): string {
        $derived = $this->derive($kind, $keyVersion);

        return hash_hmac(
            'sha256',
            self::frame(
                self::TAG,
                $actor->type->value,
                $actor->id,
                $purpose->value,
                (string) $flowId,
                $kind->value,
                (string) $keyVersion,
                $code,
            ),
            $derived,
            true,
        );
    }

    /**
     * The length-prefixed frame of the given fields.
     *
     * Public for the test that pins its layout; it is not part of any consumer contract.
     */
    public static function frame(#[SensitiveParameter] string ...$fields): string
    {
        $frame = '';

        foreach ($fields as $field) {
            $frame .= pack('N', strlen($field)) . $field;
        }

        return $frame;
    }

    private function derive(CodeKind $kind, int $keyVersion): string
    {
        try {
            $master = $this->keys->masterKey($keyVersion);
        } catch (Throwable) {
            throw new VerificationKeyUnavailableException('A fingerprint key is unavailable.');
        }

        if (strlen($master) < HashKeyProviderInterface::MIN_KEY_BYTES) {
            throw new VerificationKeyUnavailableException('A fingerprint key is shorter than the required minimum.');
        }

        return hash_hkdf('sha256', $master, self::LENGTH, self::frame(self::TAG, $kind->value, (string) $keyVersion));
    }
}
