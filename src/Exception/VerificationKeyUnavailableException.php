<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

/**
 * A fingerprint key required for the operation is not available, or is shorter than the minimum.
 *
 * It is an infrastructure failure: the operation rolls back completely, charges nothing to the guess budget and
 * never accepts a code. The host should be alerted.
 */
final class VerificationKeyUnavailableException extends VerificationInfrastructureException {}
