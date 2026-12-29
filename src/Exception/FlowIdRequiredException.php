<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * More than one live flow is allowed for the scope, so verification must name the flow. Reserved for a future
 * `maxLiveFlows` greater than 1; this contract version never throws it.
 */
final class FlowIdRequiredException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
