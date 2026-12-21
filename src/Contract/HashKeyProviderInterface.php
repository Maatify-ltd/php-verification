<?php

declare(strict_types=1);

namespace Maatify\Verification\Contract;

use Maatify\Verification\Exception\VerificationKeyUnavailableException;

/**
 * Supplies the master key material that code fingerprints are derived from.
 *
 * Each stored fingerprint carries the key version it was made with. A superseded version stays available for as
 * long as the longest code lifetime that used it, then may be withdrawn. The library checks only the length of a
 * key; its entropy is the host's responsibility: a master key is generated with a secure random source (for
 * example `random_bytes(32)`) or held by a secrets manager, and is never a typed string or password.
 */
interface HashKeyProviderInterface
{
    /** Shortest master key the library accepts, in bytes. */
    public const MIN_KEY_BYTES = 32;

    /**
     * The version used to fingerprint newly issued codes: 1 to 65535, the range a stored code row holds. Any other
     * value is refused as {@see VerificationKeyUnavailableException::invalid()} before the code row is written. The
     * flow may already be started and committed by then: `issue` starts it in its own transaction first, and after
     * this refusal releases it on a best-effort basis.
     *
     * @throws VerificationKeyUnavailableException When no current key can be provided. This is the only way to report
     *                                              it: any other throwable is treated as the host's own failure and
     *                                              reaches the caller unchanged. A key store that cannot answer now
     *                                              is the default (retryable); a version that is invalid as
     *                                              configured is `VerificationKeyUnavailableException::invalid()`.
     */
    public function currentKeyVersion(): int;

    /**
     * The master key of a version, at least {@see self::MIN_KEY_BYTES} bytes of random data.
     *
     * @param int $keyVersion A version returned earlier by this provider.
     *
     * @throws VerificationKeyUnavailableException When the version cannot be supplied. Withdrawn, unknown or
     *                                              shorter than the minimum is a configuration fault: throw
     *                                              `VerificationKeyUnavailableException::invalid()` (not retryable);
     *                                              a key store that did not answer is the default (retryable). Any
     *                                              other throwable reaches the caller unchanged.
     */
    public function masterKey(int $keyVersion): string;
}
