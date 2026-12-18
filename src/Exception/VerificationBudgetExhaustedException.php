<?php

declare(strict_types=1);

namespace Maatify\Verification\Exception;

/**
 * The shared guess budget of the scope is exhausted. No comparison was made and no counter changed; the caller
 * may retry after `retryAfterSeconds`.
 */
final class VerificationBudgetExhaustedException extends VerificationRateLimitedException {}
