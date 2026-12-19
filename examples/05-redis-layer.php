<?php

declare(strict_types=1);

// Example 5: the optional Redis layer (read cache and issuance throttle), over Predis.
//
//   Input        a Redis client library you chose (here Predis; phpredis has its own bridge) wrapped by a bridge
//   Public call  the same service, with two optional constructor arguments: `throttle` and `cache`
//   Result       the same decisions; the cache only speeds display reads, the throttle only refuses early
//   Boundary     Redis is not a source of truth: flushing it loses counts and cached views, never a decision
//
//   VERIFICATION_EXAMPLE_REDIS_HOST / VERIFICATION_EXAMPLE_REDIS_PORT   a disposable Redis (7.x) you can flush

use Maatify\Verification\Enum\ReadConsistency;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Redis\Client\PredisScriptClient;
use Maatify\Verification\Redis\RedisIssuanceThrottle;
use Maatify\Verification\Redis\RedisReadCache;
use Maatify\Verification\Value\VerificationPurpose;
use Predis\Client;

require __DIR__ . '/bootstrap.php';

$host = getenv('VERIFICATION_EXAMPLE_REDIS_HOST');
$port = getenv('VERIFICATION_EXAMPLE_REDIS_PORT');

if (!is_string($host) || $host === '' || !is_string($port) || $port === '' || !class_exists(Client::class)) {
    fwrite(STDERR, 'Set VERIFICATION_EXAMPLE_REDIS_HOST and VERIFICATION_EXAMPLE_REDIS_PORT and install predis/predis (a dev dependency here).' . PHP_EOL);
    exit(2);
}

// Timeouts are mandatory: a client without them could hang a request forever, so the bridge refuses it.
$redis = new Client(['scheme' => 'tcp', 'host' => $host, 'port' => (int) $port, 'timeout' => 1.0, 'read_write_timeout' => 1.0]);
$bridge = new PredisScriptClient($redis);

$policy = examplePolicy('email_verification');
$registry = new VerificationPolicyRegistry([$policy]);
// One prefix per deployment generation. The history declaration is mandatory: it states, without a default, whether
// every earlier prefix this deployment ever used is accounted for, which is what makes erasure provable.
$prefix = 'example:' . bin2hex(random_bytes(4)) . ':';
$history = ['complete' => true, 'retired' => []];

$cache = new RedisReadCache($bridge, $registry, $prefix . 'c:', $history);
$throttle = new RedisIssuanceThrottle($bridge, $registry, $prefix . 't:', $history);
$service = exampleService(examplePdo(), [$policy], $cache, $throttle);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

exampleStep('1. issue, then read through the Redis cache');
$service->issue($actor, $purpose);
$first = $service->inspect($actor, $purpose, ReadConsistency::Cached);
$second = $service->inspect($actor, $purpose, ReadConsistency::Cached);
exampleExpect($first->liveFlows[0]->flowId->equals($second->liveFlows[0]->flowId), 'the cached view equals the fresh one');

exampleStep('2. the throttle counts in Redis and refuses early with a wait');
$tight = new RedisIssuanceThrottle(
    $bridge,
    new VerificationPolicyRegistry([new \Maatify\Verification\Policy\VerificationPolicy(
        actorType: $policy->actorType,
        purpose: $policy->purpose,
        codeKind: $policy->codeKind,
        codeLength: $policy->codeLength,
        ttlSeconds: $policy->ttlSeconds,
        maxAttempts: $policy->maxAttempts,
        verificationFailureBudget: $policy->verificationFailureBudget,
        failureBudgetWindowSeconds: $policy->failureBudgetWindowSeconds,
        resendCooldownSchedule: $policy->resendCooldownSchedule,
        resendCooldownWindowSeconds: $policy->resendCooldownWindowSeconds,
        issuanceLimits: [3600 => 2],
    )]),
    $prefix . 'tight:',
    $history,
);
$tight->assertAllowed($actor->type, $actor->id, $purpose);
$tight->assertAllowed($actor->type, $actor->id, $purpose);

try {
    $tight->assertAllowed($actor->type, $actor->id, $purpose);
    exampleExpect(false, 'the third call in the window is refused');
} catch (VerificationRateLimitedException $refused) {
    exampleExpect($refused->retryAfterSeconds > 0, 'the third call in the window is refused with a positive wait');
}

exampleStep('3. erasure reports the truth about Redis');
$report = $service->eraseActor($actor);
exampleExpect($report->isComplete(), 'the cache and the throttle were erased and verified inside Redis');
$tight->eraseActor($actor->type, $actor->id);

exampleStep('done');
