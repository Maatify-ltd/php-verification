<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;
use SensitiveParameter;

/**
 * The fingerprint of a code: HMAC-SHA-256 over an unambiguous frame, under a key derived per kind and key version.
 *
 * The frame is a list of fields, each prefixed by its length (4 bytes, big-endian), in this order: the
 * fixed tag, actor type, actor id, purpose, flow id, kind, key version, the code. No separator character exists,
 * so two different field lists can never produce the same frame. The master key is never used directly: a
 * sub-key is derived with HKDF-SHA-256 from the tag, the kind and the key version, so one key version yields
 * independent keys for OTPs and tokens. A fingerprint therefore binds the actor, the purpose, the flow, the kind
 * and the key version; whether an old flow still accepts a code is decided by the flow's state, not by this.
 *
 * A provider that cannot supply a key says so with {@see VerificationKeyUnavailableException} (the provider's
 * contract), which passes through unchanged; a key shorter than {@see HashKeyProviderInterface::MIN_KEY_BYTES} is
 * reported the same way, with no key material attached. Any other throwable from the provider is the host's own
 * failure or defect and is not converted.
 *
 * @internal
 */
final readonly class CodeFingerprinter
{
    /** The versioned domain separator, first field of every frame and part of the HKDF info. */
    public const string TAG = 'maatify/php-verification/hmac/v1';

    /** Bytes: the size of a fingerprint (HMAC-SHA-256) and of every derived key. */
    public const int LENGTH = 32;

    /** Largest key version a stored code row holds (`key_version` is `SMALLINT UNSIGNED`). */
    private const int STORED_KEY_VERSION_MAX = 65535;

    public function __construct(private HashKeyProviderInterface $keys) {}

    /**
     * The provider's current version, checked to be 1 to 65535: a version outside that range could not be stored with
     * the code, so it is a configuration fault, refused before a key is derived or the code row is written.
     *
     * @throws VerificationKeyUnavailableException From the provider unchanged, or
     *     {@see VerificationKeyUnavailableException::invalid()} (not retryable) for a version outside the range.
     */
    public function currentKeyVersion(): int
    {
        $version = $this->keys->currentKeyVersion();

        if ($version < 1 || $version > self::STORED_KEY_VERSION_MAX) {
            throw VerificationKeyUnavailableException::invalid('The current fingerprint key version is not valid.');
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
        CodeKindEnum $kind,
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

    /**
     * The sub-key of one kind and key version, derived from the provider's master key as the class describes.
     *
     * @throws VerificationKeyUnavailableException When the provider cannot supply the master key, or it is too short.
     */
    private function derive(CodeKindEnum $kind, int $keyVersion): string
    {
        $master = $this->keys->masterKey($keyVersion);

        if (strlen($master) < HashKeyProviderInterface::MIN_KEY_BYTES) {
            throw VerificationKeyUnavailableException::invalid('A fingerprint key is shorter than the required minimum.');
        }

        return hash_hkdf('sha256', $master, self::LENGTH, self::frame(self::TAG, $kind->value, (string) $keyVersion));
    }
}
