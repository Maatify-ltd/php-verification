<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * Releasing an issuance is refused, for example for an eligibility-neutral policy where a release would reveal whether an account exists.
 */
final class ReleaseNotAllowedException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
