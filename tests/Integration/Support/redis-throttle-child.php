<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process of the Redis throttle atomicity test: connects, signals `ready-<pid>` in the gate directory, waits
// for the file `go`, then makes ONE assertAllowed call and prints `allowed` or `limited`.
//
//   php redis-throttle-child.php '<json>'   with { host, port, prefix, gate }

use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\Redis\RedisIssuanceThrottle;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = array_map(static fn(mixed $value): string => is_string($value) ? $value : '', is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []);
$job = json_decode($arguments[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (!is_array($job) || !is_string($job['host'] ?? null) || !is_int($job['port'] ?? null) || !is_string($job['prefix'] ?? null) || !is_string($job['gate'] ?? null)) {
    throw new \InvalidArgumentException('Malformed job.');
}

$client = new RespClient($job['host'], $job['port']);
$client->command('PING');
$throttle = new RedisIssuanceThrottle(
    $client,
    MutableClock::at('2026-06-01 10:00:00'),
    new VerificationPolicyRegistry([Policies::email(limits: [3600 => 3])]),
    $job['prefix'],
);

touch($job['gate'] . '/ready-' . getmypid());

for ($waited = 0; !is_file($job['gate'] . '/go') && $waited < 20000; ++$waited) {
    usleep(1000);
}

try {
    $throttle->assertAllowed(new ActorType('customer'), '42', new VerificationPurpose('email_verification'));
    echo 'allowed';
} catch (VerificationRateLimitedException) {
    echo 'limited';
}
