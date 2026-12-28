<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process of SnapshotConflictTest: commits one change while the parent is in the middle of a single statement.
//
// It takes the user lock `go`, signals `ready`, then waits for the user lock `reached`, which the parent's statement
// releases from inside itself. It commits the change, then releases `go`, which that statement is waiting for.
//
//   php statement-peer.php '<json>'   with { gate, reached, go, sql }

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$job = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (!is_array($job) || !is_string($job['gate'] ?? null) || !is_string($job['reached'] ?? null) || !is_string($job['go'] ?? null) || !is_string($job['sql'] ?? null)) {
    throw new \InvalidArgumentException('The job needs gate, reached, go and sql.');
}

$pdo = IntegrationDatabase::connect();

$lock = static function (string $name) use ($pdo): void {
    $statement = $pdo->prepare('SELECT GET_LOCK(?, 30)');
    $statement->execute([$name]);

    if ((int) $statement->fetchColumn() !== 1) {
        throw new \RuntimeException('The lock ' . $name . ' was never free.');
    }
};

$lock($job['go']);
touch($job['gate'] . '/ready-' . getmypid());
$lock($job['reached']);
$changed = $pdo->exec($job['sql']);

echo json_encode(['result' => 'changed', 'rows' => $changed], JSON_THROW_ON_ERROR);
