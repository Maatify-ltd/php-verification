<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Service;

use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\Verification\Management\Criteria\FlowSearchCriteria;
use Maatify\Verification\Management\Criteria\ScopeSearchCriteria;
use Maatify\Verification\Management\DTO\FlowListItemDTO;
use Maatify\Verification\Management\DTO\ScopeListItemDTO;

/**
 * The read-only management side: paginated search over the verification state of every actor.
 *
 * It is a surface for the operator of the Host. Its results name actors and it is outside eligibility neutrality: a
 * status can show that a flow had a code. So the Host authorizes who may call it, and never shows it, or anything
 * derived from it, to the actor being verified or to an anonymous caller.
 *
 * Each call runs separate statements for the two counts and the page. They share one snapshot only when the caller
 * opens a transaction that gives one; otherwise a write between them can show in one and not in another. No call
 * writes, locks or charges anything, and none uses the read cache.
 *
 * The page request is normalized by `maatify/php-persistence`: a page size outside 1 to 200 is brought inside it
 * (20 when none is given), a page past the last one reads as the first, and an unknown sort key or direction falls
 * back to the default.
 */
interface VerificationManagementQueryInterface
{
    /**
     * One page of flows. `total` counts every flow on record and `filtered` those the criteria select, so a count for
     * any selection is the `filtered` of its first page.
     *
     * @return PageResultDTO<FlowListItemDTO>
     *
     * @throws \Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException When the shared paginator
     *     detects a failed statement or an invalid result.
     * @throws \PDOException When the database driver throws.
     */
    public function searchFlows(FlowSearchCriteria $criteria): PageResultDTO;

    /**
     * One page of scopes, with the same meaning of `total` and `filtered`.
     *
     * @return PageResultDTO<ScopeListItemDTO>
     *
     * @throws \Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException When the shared paginator
     *     detects a failed statement or an invalid result.
     * @throws \PDOException When the database driver throws.
     */
    public function searchScopes(ScopeSearchCriteria $criteria): PageResultDTO;
}
