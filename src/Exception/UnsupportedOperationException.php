<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Unsupported\UnsupportedOperationMaatifyException;

/**
 * An operation the object refuses on purpose, such as serializing an issued code or a consume reservation: the
 * secret must not leave the process through a serializer, a cache or a log.
 */
final class UnsupportedOperationException extends UnsupportedOperationMaatifyException implements VerificationExceptionInterface {}
