<?php

declare(strict_types=1);

// Example 4: the optional read cache, for display only.
//
//   Input        a cache that implements VerificationReadCacheInterface. InMemoryReadCache lives in one PHP process, so
//                it fits a long-running worker or a test; to share a cache between processes see example 5 (Redis)
//   Public call  inspect(..., ReadConsistencyEnum::Cached)
//   Result       the same FlowViewDTO, from the cache when it can, from the database otherwise
//   Boundary     the cache never decides anything. When it reports an outage (VerificationInfrastructureException) on a
//                read, the database answers and the failure is logged; any other error of the cache reaches you. After a
//                commit of your own transaction you drop the actor yourself

use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\Contract\Conformance\ReadCacheConformance;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$pdo = examplePdo();
$clock = new ExampleClock();
$cache = new InMemoryReadCache($clock);
$policy = examplePolicy('email_verification');
$service = exampleService($pdo, [$policy], $cache, clock: $clock);
$otherProcess = exampleService($pdo, [$policy], new InMemoryReadCache($clock), clock: $clock); // it has a cache of its own
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

/** Attempts left on the live flow as a view shows them, or null when it shows no live flow. */
$shown = static fn(ReadConsistencyEnum $consistency): ?int => ($service->inspect($actor, $purpose, $consistency)->liveFlows[0] ?? null)?->flowAttemptsRemaining;

$issued = $service->issue($actor, $purpose);

if (!$issued instanceof IssuedDTO) {
    exampleFail('a code must be issued');
}

$wrong = exampleWrong($issued->code->reveal());

exampleStep('1. the first cached read fills the cache, the next one is served from it');
exampleExpect($shown(ReadConsistencyEnum::Cached) === 3, 'the first read shows 3 attempts');
exampleRefused($otherProcess, $actor, $purpose, $wrong, 'another process refuses a wrong code');
exampleExpect($shown(ReadConsistencyEnum::Cached) === 3, 'the cached view did not see it: display only, never decide on it');
exampleExpect($shown(ReadConsistencyEnum::Fresh) === 2, 'a Fresh read shows the 2 attempts that are left');

exampleStep('2. a cached view lags by its lifetime at most (readCacheTtlSeconds, 30 by default)');
$clock->advance(30);
exampleExpect($shown(ReadConsistencyEnum::Cached) === 2, 'the entry is over, so the database was read');

exampleStep('3. a write that this service commits itself drops the actor');
exampleRefused($service, $actor, $purpose, $wrong, 'a wrong code again');
exampleExpect($shown(ReadConsistencyEnum::Cached) === 1, 'the cached view did not survive the write');

exampleStep('4. inside your own transaction the library cannot know when you commit, so you drop the actor');
exampleTransaction($pdo, static fn() => $service->invalidateAllFor($actor, ownership: TransactionOwnershipEnum::Consumer));
exampleExpect($shown(ReadConsistencyEnum::Fresh) === null && $shown(ReadConsistencyEnum::Cached) === 1, 'the flow has ended, and the cached view still shows it');
$cache->invalidateActor($actor); // after the commit
exampleExpect($shown(ReadConsistencyEnum::Cached) === null, 'now the cached view is up to date');

exampleStep('5. a cache you write yourself must pass the conformance suite, its lifetime included');
exampleExpect(
    ReadCacheConformance::failures(static fn() => new InMemoryReadCache($clock), $clock->advance(...)) === [],
    'the shipped cache conforms; on a shared backend also race put() against invalidateActor()',
);

$service->eraseActor($actor);
exampleStep('done');
