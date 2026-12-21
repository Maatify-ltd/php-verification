<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process standing for a consumer: it connects through a given port (a fault proxy), opens its own
// transaction, calls `finalizeConsumption` and then COMMITs, and prints what happened as JSON.
//
//   php consume-child.php '<json>'   with { port, flow, token, until, clock }

use DateTimeImmutable;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\FlowId;
use PDO;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$job = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (!is_array($job)) {
    throw new \InvalidArgumentException('The job must be a JSON object.');
}

$text = static function (string $key) use ($job): string {
    $value = $job[$key] ?? null;

    return is_string($value) || is_int($value) ? (string) $value : throw new \InvalidArgumentException('Job field ' . $key . ' is missing.');
};

$dsn = (string) getenv('VERIFICATION_INTEGRATION_DB_DSN');
$proxied = (string) preg_replace('/port=\d+/', 'port=' . $text('port'), (string) preg_replace('/host=[^;]+/', 'host=127.0.0.1', $dsn));

$pdo = new PDO($proxied, (string) getenv('VERIFICATION_INTEGRATION_DB_USER'), (string) getenv('VERIFICATION_INTEGRATION_DB_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$service = VerificationFactory::fromPdo(
    $pdo,
    new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
    StaticKeys::single(),
    MutableClock::at($text('clock')),
);

$reservation = new ConsumeReservation(new FlowId((int) $text('flow')), $text('token'), new DateTimeImmutable($text('until') . ' UTC'));
$verdict = ['finalized' => false, 'commit' => 'not reached'];

try {
    $pdo->beginTransaction();
    $service->finalizeConsumption($reservation);
    $verdict['finalized'] = true;
    $pdo->commit();
    $verdict['commit'] = 'ok';
} catch (\Throwable $exception) {
    $verdict['commit'] = 'error';
    $verdict['error'] = $exception::class;
}

echo json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";
