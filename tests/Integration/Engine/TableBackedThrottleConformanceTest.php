<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Engine;

use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Contract\Conformance\IssuanceThrottleConformance;
use Maatify\Verification\Tests\Support\LedgerCommittingThrottle;
use Maatify\Verification\Tests\Support\Policies;

/**
 * The built-in, ledger-backed throttle must pass the same shared suite as any other throttle (plan 4A item 12),
 * through real ledger commits on MariaDB 11.4 and a clock the suite moves. Each rule starts from an empty ledger.
 */
final class TableBackedThrottleConformanceTest extends EngineTestCase
{
    /** @param array<int, int> $limits */
    private function throttle(array $limits): IssuanceThrottleInterface
    {
        $this->pdo->exec('DELETE FROM `' . Tables::CODES . '`');
        $this->pdo->exec('DELETE FROM `' . Tables::LEDGER . '`');
        $this->pdo->exec('DELETE FROM `' . Tables::SCOPES . '`');

        return new LedgerCommittingThrottle($this->pdo, $this->clock, new VerificationPolicyRegistry([Policies::email(limits: $limits), Policies::reset($limits)]));
    }

    public function testTheTableBackedThrottleConformsThroughRealLedgerCommits(): void
    {
        $failures = IssuanceThrottleConformance::failures(
            fn(array $limits): IssuanceThrottleInterface => $this->throttle($limits),
            fn(int $seconds) => $this->clock->advance('+' . $seconds . ' seconds'),
        );

        self::assertSame([], $failures, implode("\n", $failures));
    }
}
