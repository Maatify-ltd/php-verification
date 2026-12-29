<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Service;

use DateTimeImmutable;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\Management\Criteria\FlowSearchCriteria;
use Maatify\Verification\Management\Criteria\ScopeSearchCriteria;
use Maatify\Verification\Management\DTO\ScopeListItemDTO;
use Maatify\Verification\Management\Repository\Pdo\ManagementQueryRepository;
use Maatify\Verification\Service\GuessBudget;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/** The management search over the library's own tables. Build it with `VerificationFactory::managementFromPdo()`. */
final readonly class VerificationManagementQuery implements VerificationManagementQueryInterface
{
    /**
     * @param ManagementQueryRepository $queries The reads; internal, which is why the factory builds this class.
     * @param VerificationPolicyRegistry $policies The policies the service uses: they give the guess budget of a scope.
     * @param ClockInterface $clock The only source of time; the same as the service's.
     */
    public function __construct(
        private ManagementQueryRepository $queries,
        private VerificationPolicyRegistry $policies,
        private ClockInterface $clock,
    ) {}

    /** @see VerificationManagementQueryInterface::searchFlows() */
    public function searchFlows(FlowSearchCriteria $criteria): PageResultDTO
    {
        return $this->queries->searchFlows($criteria, $this->clock->now());
    }

    /** @see VerificationManagementQueryInterface::searchScopes() */
    public function searchScopes(ScopeSearchCriteria $criteria): PageResultDTO
    {
        $now = $this->clock->now();

        return $this->queries->searchScopes(
            $criteria,
            $this->policies->all(),
            $now,
            fn(ScopeRowDTO $scope, ?int $pendingMark, bool $hasLiveFlow): ScopeListItemDTO => $this->scopeItem($scope, $pendingMark, $hasLiveFlow, $now),
        );
    }

    /** The scope as listed, with its guess budget as `verify` would see it at `$now`. */
    private function scopeItem(ScopeRowDTO $scope, ?int $pendingMark, bool $hasLiveFlow, DateTimeImmutable $now): ScopeListItemDTO
    {
        $actorType = new ActorType($scope->actorType);
        $purpose = new VerificationPurpose($scope->purpose);
        $counted = null;
        $budget = null;
        $exhausted = null;
        $windowEndsAt = null;

        if ($this->policies->has($actorType, $purpose)) {
            $policy = $this->policies->get($actorType, $purpose);
            $current = GuessBudget::withPendingReset($scope, $pendingMark, $now);
            $counted = GuessBudget::count($current, $policy, $now);
            $budget = $policy->verificationFailureBudget;
            $exhausted = GuessBudget::isExhausted($current, $policy, $now);
            $end = GuessBudget::windowEnd($current, $policy);
            $windowEndsAt = $end !== null && $end > $now ? $end : null;
        }

        return new ScopeListItemDTO(
            new ActorKey($actorType, $scope->actorId),
            $purpose,
            $scope->createdAt,
            $scope->latestFlowId === null ? null : new FlowId($scope->latestFlowId),
            $hasLiveFlow,
            $counted,
            $budget,
            $exhausted,
            $windowEndsAt,
        );
    }
}
