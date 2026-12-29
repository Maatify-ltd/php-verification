<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Criteria;

use DateTimeImmutable;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Management\Enum\FlowStatusEnum;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * Selects flows for a management listing. Every filter is optional and the given ones are combined with AND; none
 * given selects every flow still on record. Time windows are half-open: the start is included and the end is not.
 *
 * Sort keys of the page request: `id` (the default, newest first), `created_at`, `expires_at`, `ended_at`,
 * `flow_attempts`, `actor_id`.
 */
final readonly class FlowSearchCriteria
{
    /**
     * @param PageRequest $pageRequest The page, its size and the sort.
     * @param ?ActorType $actorType Flows of this actor type.
     * @param ?string $actorId Flows of the actor id spelled exactly so.
     * @param ?string $actorIdPrefix Flows of the actor ids that start so, byte for byte.
     * @param ?VerificationPurpose $purpose Flows of this purpose.
     * @param ?FlowId $flowId This flow only.
     * @param ?list<FlowStatusEnum> $statuses Flows in any of these statuses at the time of the read.
     * @param ?DateTimeImmutable $createdFrom Started at or after.
     * @param ?DateTimeImmutable $createdUntil Started before.
     * @param ?DateTimeImmutable $expiresFrom Expiry at or after.
     * @param ?DateTimeImmutable $expiresUntil Expiry before.
     * @param ?DateTimeImmutable $endedFrom End recorded at or after; a flow with no recorded end never matches.
     * @param ?DateTimeImmutable $endedUntil End recorded before; a flow with no recorded end never matches.
     * @param ?int $minAttemptsUsed At least this many attempts used on the flow.
     * @param ?int $maxAttemptsUsed At most this many attempts used on the flow.
     *
     * @throws InvalidValueException When an actor id or prefix is malformed, a window or range is empty, a bound of a
     *     window is outside the years 1000 to 9999 in UTC, a number of attempts is negative, or `$statuses` is
     *     empty, not a list, or holds another type.
     */
    public function __construct(
        public PageRequest $pageRequest = new PageRequest(),
        public ?ActorType $actorType = null,
        public ?string $actorId = null,
        public ?string $actorIdPrefix = null,
        public ?VerificationPurpose $purpose = null,
        public ?FlowId $flowId = null,
        public ?array $statuses = null,
        public ?DateTimeImmutable $createdFrom = null,
        public ?DateTimeImmutable $createdUntil = null,
        public ?DateTimeImmutable $expiresFrom = null,
        public ?DateTimeImmutable $expiresUntil = null,
        public ?DateTimeImmutable $endedFrom = null,
        public ?DateTimeImmutable $endedUntil = null,
        public ?int $minAttemptsUsed = null,
        public ?int $maxAttemptsUsed = null,
    ) {
        CriteriaRules::actorId($actorId, 'actorId');
        CriteriaRules::actorId($actorIdPrefix, 'actorIdPrefix');
        CriteriaRules::window($createdFrom, $createdUntil, 'created');
        CriteriaRules::window($expiresFrom, $expiresUntil, 'expires');
        CriteriaRules::window($endedFrom, $endedUntil, 'ended');
        self::statuses($statuses);

        if (($minAttemptsUsed !== null && $minAttemptsUsed < 0) || ($maxAttemptsUsed !== null && $maxAttemptsUsed < 0)) {
            throw new InvalidValueException('A number of attempts cannot be negative.');
        }

        if ($minAttemptsUsed !== null && $maxAttemptsUsed !== null && $minAttemptsUsed > $maxAttemptsUsed) {
            throw new InvalidValueException('The smallest number of attempts cannot exceed the largest.');
        }
    }

    /**
     * PHP does not check the elements of an array argument, so the documented element type is enforced here.
     *
     * @param ?array<mixed> $statuses
     */
    private static function statuses(?array $statuses): void
    {
        if ($statuses === null) {
            return;
        }

        if ($statuses === [] || !array_is_list($statuses)) {
            throw new InvalidValueException('statuses must be a non-empty list, or null for every status.');
        }

        foreach ($statuses as $status) {
            if (!$status instanceof FlowStatusEnum) {
                throw new InvalidValueException('statuses must hold FlowStatusEnum values only.');
            }
        }
    }
}
