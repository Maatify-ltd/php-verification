<?php

declare(strict_types=1);

// Example 8: the operator's side: search the flows and the scopes of every actor, one page at a time.
//
//   Input        a FlowSearchCriteria or a ScopeSearchCriteria: any filters, plus a PageRequest
//   Public call  VerificationFactory::managementFromPdo()->searchFlows() / searchScopes()
//   Result       a PageResultDTO: the items of the page, total (on record) and filtered (matching)
//   Boundary     the results name actors: you decide who may see them; never the actor being verified
//
// The search covers every actor of the tables, so the counts include what other runs left there.

use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\SharedCommon\Infrastructure\SystemClock;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Management\Criteria\FlowSearchCriteria;
use Maatify\Verification\Management\Criteria\ScopeSearchCriteria;
use Maatify\Verification\Management\Enum\FlowStatusEnum;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$pdo = examplePdo();
$policy = examplePolicy('email_verification');
$service = exampleService($pdo, [$policy]);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

exampleStep('1. one actor asks for a code and types it wrong');
$service->issue($actor, $purpose);

try {
    $service->verify($actor, $purpose, 'not-the-code');
    exampleFail('a wrong code must be refused');
} catch (InvalidVerificationCodeException) {
    exampleExpect(true, 'the wrong code is refused and counted');
}

$management = VerificationFactory::managementFromPdo($pdo, new VerificationPolicyRegistry([$policy]), new SystemClock(new DateTimeZone('UTC')));

exampleStep('2. the flows that wait for a code, newest first');
$flows = $management->searchFlows(new FlowSearchCriteria(
    pageRequest: new PageRequest(page: 1, perPage: 10),
    actorId: $actor->id,
    statuses: [FlowStatusEnum::Pending],
));
exampleExpect($flows->filtered === 1 && $flows->data[0]->flowAttemptsUsed === 1, 'one pending flow with one attempt used');

exampleStep('3. a count is the filtered of a first page: flows started since midnight');
$today = $management->searchFlows(new FlowSearchCriteria(
    pageRequest: new PageRequest(perPage: 1),
    createdFrom: new DateTimeImmutable('today', new DateTimeZone('UTC')),
));
exampleExpect($today->filtered >= 1 && count($today->data) === 1, 'filtered counts every match, whatever the page size');

exampleStep('4. the scopes with at least one attempt counted in their running window');
$scopes = $management->searchScopes(new ScopeSearchCriteria(actorId: $actor->id, minCountedAttempts: 1));
exampleExpect(
    $scopes->filtered === 1 && $scopes->data[0]->countedAttempts === 1 && $scopes->data[0]->budgetExhausted === false,
    'the actor has one attempt counted and budget left',
);

$service->eraseActor($actor);
exampleStep('done');
