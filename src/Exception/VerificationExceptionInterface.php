<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Throwable;

/**
 * Marker implemented by every exception this library throws on purpose, so a consumer can catch the whole family.
 *
 * Each concrete exception also extends the `maatify/exceptions` hierarchy and therefore carries its own category
 * and HTTP status through `ApiAwareExceptionInterface`; the library imposes no HTTP layer. No exception message,
 * metadata or trace argument ever carries a raw code, a key or derived key material.
 */
interface VerificationExceptionInterface extends Throwable {}
