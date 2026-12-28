<?php

declare(strict_types=1);

// Example 5: the optional Redis layer (read cache and issuance throttle), over Predis.
//
//   Input        a Redis client library you chose (here Predis; phpredis has its own bridge) wrapped by a bridge
//   Public call  the same service, with two optional arguments of VerificationFactory::fromPdo(): `throttle` and `cache`
//   Result       the same verification decisions from the database; the cache only speeds display reads and the
//                throttle refuses issuance early from counts kept in Redis
//   Boundary     Redis is not a source of truth: flushing it loses throttle counts (a weaker issuance limit) and
//                cached views, never a verification decision
//
//   VERIFICATION_EXAMPLE_REDIS_HOST / VERIFICATION_EXAMPLE_REDIS_PORT   a disposable Redis (7.x) you can flush.
//   For brevity this example reaches both components through ONE endpoint; a deployment uses two instances (cache:
//   no persistence, eviction allowed; throttle: noeviction and persistence), each with its own connection below.

use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Adapter\Redis\Client\PredisScriptClient;
use Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle;
use Maatify\Verification\Adapter\Redis\RedisReadCache;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Predis\Client;

require __DIR__ . '/bootstrap.php';

$host = getenv('VERIFICATION_EXAMPLE_REDIS_HOST');
$port = getenv('VERIFICATION_EXAMPLE_REDIS_PORT');

if (!is_string($host) || $host === '' || !is_string($port) || $port === '' || !class_exists(Client::class)) {
    fwrite(STDERR, 'Set VERIFICATION_EXAMPLE_REDIS_HOST and VERIFICATION_EXAMPLE_REDIS_PORT and install predis/predis (a dev dependency here).' . PHP_EOL);
    exit(2);
}

// Timeouts are mandatory: a client without them could hang a request forever, so the bridge refuses it.
// Two independent connections, one per component (here they happen to point at the same disposable endpoint).
$connect = static fn(): PredisScriptClient => new PredisScriptClient(new Client(['scheme' => 'tcp', 'host' => $host, 'port' => (int) $port, 'timeout' => 1.0, 'read_write_timeout' => 1.0]));
$cacheBridge = $connect();
$throttleBridge = $connect();

$policy = examplePolicy('email_verification');
$registry = new VerificationPolicyRegistry([$policy]);
// One prefix per deployment generation. The history declaration is mandatory: it states, without a default, whether
// every earlier prefix this deployment ever used is accounted for, which is what makes erasure provable.
$prefix = 'example:' . bin2hex(random_bytes(4)) . ':';
$history = ['complete' => true, 'retired' => []];

$cache = new RedisReadCache($cacheBridge, $registry, $prefix . 'c:', $history);
$throttle = new RedisIssuanceThrottle($throttleBridge, $registry, $prefix . 't:', $history);
$service = exampleService(examplePdo(), [$policy], $cache, $throttle);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

exampleStep('1. issue, then read through the Redis cache');
$service->issue($actor, $purpose);
$fresh = $service->inspect($actor, $purpose, ReadConsistencyEnum::Fresh);
$service->inspect($actor, $purpose, ReadConsistencyEnum::Cached); // the first Cached read fills the cache
$cached = $service->inspect($actor, $purpose, ReadConsistencyEnum::Cached); // the second one is served from Redis
exampleExpect($fresh == $cached, 'the cached view equals the Fresh view read from the database');

exampleStep('2. the throttle counts in Redis and refuses early with a wait');
$tight = new RedisIssuanceThrottle(
    $throttleBridge,
    new VerificationPolicyRegistry([new \Maatify\Verification\Config\VerificationPolicy(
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
