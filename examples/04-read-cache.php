<?php

declare(strict_types=1);

// Example 4: the optional read cache, for display only.
//
//   Input        a cache that implements VerificationReadCacheInterface (the in-memory one ships; a Redis one is yours)
//   Public call  inspect(..., ReadConsistency::Cached)
//   Result       the same FlowView, from the cache when it can, from the database otherwise
//   Boundary     the cache never decides anything; a failing cache is ignored and logged

use Maatify\SharedCommon\Infrastructure\SystemClock;
use Maatify\Verification\Cache\InMemoryReadCache;
use Maatify\Verification\Enum\ReadConsistency;
use Maatify\Verification\Testing\ReadCacheConformance;
use Maatify\Verification\Value\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$clock = new SystemClock(new DateTimeZone('UTC'));
$cache = new InMemoryReadCache($clock);
$service = exampleService(examplePdo(), [examplePolicy('email_verification')], $cache);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

$service->issue($actor, $purpose);

exampleStep('1. the first cached read fills the cache, the second is served from it');
$first = $service->inspect($actor, $purpose, ReadConsistency::Cached);
$second = $service->inspect($actor, $purpose, ReadConsistency::Cached);
exampleExpect($first->liveFlows[0]->flowId->equals($second->liveFlows[0]->flowId), 'the same view');

exampleStep('2. any write of the library drops the actor, so a later read is fresh');
$service->invalidateAllFor($actor);
exampleExpect($service->inspect($actor, $purpose, ReadConsistency::Cached)->liveFlows === [], 'the cached view did not survive the write');

exampleStep('3. a cache you write yourself must pass the conformance suite');
exampleExpect(ReadCacheConformance::failures(static fn() => new InMemoryReadCache($clock)) === [], 'the shipped cache conforms');

$service->eraseActor($actor);
exampleStep('done');
