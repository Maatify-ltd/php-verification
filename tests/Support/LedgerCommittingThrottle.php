<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Enum\FlowState;
use Maatify\Verification\Persistence\FlowRepository;
use Maatify\Verification\Persistence\ScopeRepository;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Throttle\TableBackedIssuanceThrottle;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;
use PDO;
use Throwable;

/**
 * The table-backed throttle made observable as a plain {@see IssuanceThrottleInterface} for the shared conformance
 * suite. The real throttle only reads: its "consumption" is the ledger entry the engine inserts in the same
 * transaction. This fixture performs exactly those two steps with the library's own classes, in one transaction:
 * the scope lock, the real throttle check at the clock's instant, and, when allowed, the ledger entry through
 * `FlowRepository::insertOpen`, committed, then ended so the next call can insert again (the entry stays in the
 * ledger, which counts every state). A refusal rolls back and consumes nothing. Nothing of the production contract
 * is adapted: only the caller is.
 */
final readonly class LedgerCommittingThrottle implements IssuanceThrottleInterface
{
    private TableBackedIssuanceThrottle $throttle;
    private ScopeRepository $scopes;
    private FlowRepository $flows;

    public function __construct(private PDO $pdo, private ClockInterface $clock, private VerificationPolicyRegistry $policies)
    {
        $this->throttle = new TableBackedIssuanceThrottle($pdo, $clock, $policies);
        $this->scopes = new ScopeRepository($pdo);
        $this->flows = new FlowRepository($pdo);
    }

    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
    {
        $now = $this->clock->now();
        $policy = $this->policies->get($actorType, $purpose);
        $this->pdo->beginTransaction();

        try {
            $scope = $this->scopes->lock(new ActorKey($actorType, $actorId), $purpose, $now);
            $this->throttle->assertAllowedAt($actorType, $actorId, $purpose, $now);
            $flowId = $this->flows->insertOpen($scope->id, $now, $now->modify('+' . $policy->ttlSeconds . ' seconds'), $policy->maxAttempts);
            $this->flows->end($flowId, [FlowState::Open], FlowState::Superseded, $now);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();

            throw $exception;
        }
    }
}
