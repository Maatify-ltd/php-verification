<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process of the Redis atomicity test: hammers ONE operation of a read cache on its own Redis connection
// and prints how many times it ran.
//
//   php redis-child.php '<json>'   with { host, port, prefix, mode, op: put|invalidate, n }

use DateTimeImmutable;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\Tests\Support\Redis\Fixtures;
use Maatify\Verification\Tests\Support\Redis\RespClient;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = array_map(static fn(mixed $value): string => is_string($value) ? $value : '', is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []);
$job = json_decode($arguments[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (!is_array($job) || !is_string($job['host'] ?? null) || !is_int($job['port'] ?? null) || !is_string($job['prefix'] ?? null)
    || !is_string($job['mode'] ?? null) || !is_string($job['op'] ?? null) || !is_int($job['n'] ?? null)) {
    throw new \InvalidArgumentException('Malformed job.');
}

$client = RespClient::connectProven($job['host'], $job['port'], (string) getenv('VERIFICATION_INTEGRATION_RUN_TOKEN'));
$cache = Fixtures::cache($client, $job['prefix']);
$actor = new ActorKey(new ActorType('customer'), '42');
$view = new FlowViewDTO([], false, null);
$done = 0;

for ($i = 0; $i < $job['n']; ++$i) {
    if ($job['op'] === 'put') {
        // A distinct purpose per put: a later put cannot overwrite the evidence of an earlier one.
        $cache->put($cache->beginRead($actor), new VerificationPurpose('purpose_' . $i), $view, 60);
    } else {
        $cache->invalidateActor($actor);
    }

    ++$done;
}

echo json_encode(['done' => $done, 'at' => (new DateTimeImmutable())->format('U.u')], JSON_THROW_ON_ERROR);
