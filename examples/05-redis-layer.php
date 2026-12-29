<?php

declare(strict_types=1);

// Example 5: the optional Redis layer (read cache and issuance throttle), over Predis.
//
//   Input        a Redis client library you chose (here Predis; phpredis has its own bridge) wrapped by a bridge
//   Public call  the same service, with two optional arguments of VerificationFactory::fromPdo(): `throttle` and `cache`
//   Result       the same verification decisions from the database; the cache only speeds display reads and the
//                throttle refuses issuance early from counts kept in Redis
//   Boundary     Redis is not a source of truth: flushing it loses throttle counts (a weaker issuance limit) and
//                cached views, never a verification decision. While it is down, cached reads come from the database
//                and starting a flow is refused (VerificationInfrastructureException)
//
//   VERIFICATION_EXAMPLE_REDIS_HOST / VERIFICATION_EXAMPLE_REDIS_PORT   a disposable Redis (7.x) you can flush.
//   For brevity this example reaches both components through ONE endpoint; a deployment uses two instances (cache:
//   no persistence, eviction allowed; throttle: noeviction and persistence), each with its own connection below.

use Maatify\Verification\Adapter\Redis\Client\PredisScriptClient;
use Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle;
use Maatify\Verification\Adapter\Redis\RedisReadCache;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Predis\Client;

require __DIR__ . '/bootstrap.php';

$host = getenv('VERIFICATION_EXAMPLE_REDIS_HOST');
$port = getenv('VERIFICATION_EXAMPLE_REDIS_PORT');

if (!is_string($host) || $host === '' || !is_string($port) || $port === '' || !class_exists(Client::class)) {
    fwrite(STDERR, 'Set VERIFICATION_EXAMPLE_REDIS_HOST and VERIFICATION_EXAMPLE_REDIS_PORT and install predis/predis (a dev dependency here).' . PHP_EOL);
    exit(2);
}

// Timeouts are mandatory: a client without them could hang a request forever, so the bridge refuses it. It also refuses
// automatic retries (`retry`), because a script that already ran must not run again.
// Two independent connections, one per component (here they happen to point at the same disposable endpoint).
$connect = static fn(): PredisScriptClient => new PredisScriptClient(new Client(['scheme' => 'tcp', 'host' => $host, 'port' => (int) $port, 'timeout' => 1.0, 'read_write_timeout' => 1.0]));
$cacheBridge = $connect();
$throttleBridge = $connect();

// Two requests an hour. A throttle you pass in is asked before the cooldown, so it also counts a request that the
// cooldown then refuses; choose the limits with that in mind.
$policy = examplePolicy('email_verification', issuanceLimits: [3600 => 2]);
$registry = new VerificationPolicyRegistry([$policy]);
// One prefix per deployment generation. The history declaration is mandatory: it states, without a default, whether
// every earlier prefix this deployment ever used is accounted for, which is what makes erasure provable.
$prefix = 'example:' . bin2hex(random_bytes(4)) . ':';
$history = ['complete' => true, 'retired' => []];

$cache = new RedisReadCache($cacheBridge, $registry, $prefix . 'c:', $history);
$throttle = new RedisIssuanceThrottle($throttleBridge, $registry, $prefix . 't:', $history);
$pdo = examplePdo();
$clock = new ExampleClock();
$service = exampleService($pdo, [$policy], $cache, $throttle, $clock);
$withoutRedis = exampleService($pdo, [$policy], clock: $clock); // a process that nobody wired to the layer
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

/** Attempts left on the live flow as a view shows them, or null when it shows no live flow. */
$shown = static fn(ReadConsistencyEnum $consistency): ?int => ($service->inspect($actor, $purpose, $consistency)->liveFlows[0] ?? null)?->flowAttemptsRemaining;

exampleStep('1. issue, then read through the Redis cache');
$issued = $service->issue($actor, $purpose);

if (!$issued instanceof IssuedDTO) {
    exampleFail('a code must be issued');
}

exampleExpect($shown(ReadConsistencyEnum::Cached) === 3, 'the first cached read fills the cache');
exampleRefused($withoutRedis, $actor, $purpose, exampleWrong($issued->code->reveal()), 'a wrong code, refused by a process that does not drop this cache');
exampleExpect($shown(ReadConsistencyEnum::Cached) === 3 && $shown(ReadConsistencyEnum::Fresh) === 2, 'the next cached read is served from Redis; wire every process to the same cache');

exampleStep('2. the throttle counts in Redis, and issue() raises its refusal');
$clock->advance(60); // past the resend cooldown. The throttle counts by the time of Redis, which has not moved
exampleExpect($service->issue($actor, $purpose) instanceof IssuedDTO, 'the second request of the hour');
$clock->advance(120);

try {
    $service->issue($actor, $purpose);
    exampleFail('the third request of the hour must be refused');
} catch (VerificationRateLimitedException $refused) {
    exampleExpect($refused->retryAfterSeconds > 0, 'the third is refused with the time to wait; the built-in throttle raises the same exception');
}

exampleStep('3. erasure reports the truth about Redis');
$report = $service->eraseActor($actor);
exampleExpect($report->cache === ErasureStatusEnum::Erased && $report->throttle === ErasureStatusEnum::Erased, 'the cache and the throttle were erased and verified inside Redis');
exampleExpect($report->isComplete(), 'and the database too, so the erasure is complete');

exampleStep('done');
