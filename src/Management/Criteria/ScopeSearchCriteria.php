<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Criteria;

use DateTimeImmutable;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Selects scopes, one per actor and purpose, for a management listing. Every filter is optional and the given ones
 * are combined with AND; none given selects every scope still on record. The time window is half-open: the start is
 * included and the end is not.
 *
 * The two guess-budget filters need the rules of a policy, so with either of them a scope whose actor type and
 * purpose have no registered policy never matches.
 *
 * Sort keys of the page request: `id` (the default, newest first), `created_at`, `actor_id`.
 */
final readonly class ScopeSearchCriteria
{
    /**
     * @param PageRequest $pageRequest The page, its size and the sort.
     * @param ?ActorType $actorType Scopes of this actor type.
     * @param ?string $actorId Scopes of the actor id spelled exactly so.
     * @param ?string $actorIdPrefix Scopes of the actor ids that start so, byte for byte.
     * @param ?VerificationPurpose $purpose Scopes of this purpose.
     * @param ?DateTimeImmutable $createdFrom First seen at or after.
     * @param ?DateTimeImmutable $createdUntil First seen before.
     * @param ?bool $hasLiveFlow Whether a flow of the scope is pending or reserved at the time of the read.
     * @param ?bool $budgetExhausted Whether the scope has used its whole guess budget at the time of the read.
     * @param ?int $minFailedAttempts At least this many attempts counted in the running budget window.
     *
     * @throws InvalidValueException When an actor id or prefix is malformed, the window is empty, or
     *     `$minFailedAttempts` is under 1.
     */
    public function __construct(
        public PageRequest $pageRequest = new PageRequest(),
        public ?ActorType $actorType = null,
        public ?string $actorId = null,
        public ?string $actorIdPrefix = null,
        public ?VerificationPurpose $purpose = null,
        public ?DateTimeImmutable $createdFrom = null,
        public ?DateTimeImmutable $createdUntil = null,
        public ?bool $hasLiveFlow = null,
        public ?bool $budgetExhausted = null,
        public ?int $minFailedAttempts = null,
    ) {
        CriteriaRules::actorId($actorId, 'actorId');
        CriteriaRules::actorId($actorIdPrefix, 'actorIdPrefix');
        CriteriaRules::window($createdFrom, $createdUntil, 'created');

        if ($minFailedAttempts !== null && $minFailedAttempts < 1) {
            throw new InvalidValueException('minFailedAttempts must be at least 1.');
        }
    }
}
