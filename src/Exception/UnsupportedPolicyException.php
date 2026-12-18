<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\Unsupported\UnsupportedOperationMaatifyException;

/**
 * A policy asks for behavior this contract version does not support, such as `maxLiveFlows` other than 1.
 */
final class UnsupportedPolicyException extends UnsupportedOperationMaatifyException implements VerificationExceptionInterface {}
