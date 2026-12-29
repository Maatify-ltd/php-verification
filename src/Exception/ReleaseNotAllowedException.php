<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;

/**
 * The issuance cannot be released because its policy is eligibility-neutral: a release would reveal whether an account
 * exists.
 */
final class ReleaseNotAllowedException extends BusinessRuleMaatifyException implements VerificationExceptionInterface {}
