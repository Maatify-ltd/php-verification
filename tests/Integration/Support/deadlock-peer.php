<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process of DeadlockTest: the other side of a real deadlock, on its own database connection.
//
// It takes the lock `hold`, signals `ready`, waits until the parent holds the lock it is about to ask for, then asks
// for `want`, which closes the cycle whichever side asks last. It first writes many rows in the same transaction, so
// the server picks the lighter transaction, the parent's, as the victim. It rolls everything back at the end.
//
//   php deadlock-peer.php '<json>'   with { gate, hold, want, probe? }
//
// How it learns that the parent holds its lock: with `probe` (a `SKIP LOCKED` select of the wanted row) it polls on a
// second connection until the row comes back missing; without it, it waits for the file `go` of the gate.

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$job = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (!is_array($job) || !is_string($job['gate'] ?? null) || !is_string($job['hold'] ?? null) || !is_string($job['want'] ?? null)) {
    throw new \InvalidArgumentException('The job needs gate, hold and want.');
}

$pdo = IntegrationDatabase::connect();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
$pdo->beginTransaction();
$pdo->exec('INSERT INTO `deadlock_weight` (`id`) SELECT `seq` FROM `seq_1_to_500`');

$fetch = static function (\PDO $connection, string $sql): int {
    $statement = $connection->query($sql);

    return $statement === false ? 0 : count($statement->fetchAll());
};

if ($fetch($pdo, $job['hold']) !== 1) {
    throw new \RuntimeException('The peer must really hold a row.');
}

$probe = $job['probe'] ?? null;
$go = $job['gate'] . '/go';
$other = IntegrationDatabase::connect();
$parentHoldsItsLock = is_string($probe)
    ? static fn(): bool => $fetch($other, $probe) === 0
    : static fn(): bool => is_file($go);

touch($job['gate'] . '/ready-' . getmypid());
$deadline = microtime(true) + 30;

while (!$parentHoldsItsLock()) {
    if (microtime(true) > $deadline) {
        throw new \RuntimeException('The parent never took its lock.');
    }

    usleep(1_000);
}

try {
    $fetch($pdo, $job['want']);
    $result = ['result' => 'survived'];
} catch (\PDOException $exception) {
    $code = $exception->errorInfo[1] ?? null;
    $result = ['result' => 'failed', 'code' => is_int($code) ? $code : 0];
}

if ($pdo->inTransaction()) {
    $pdo->rollBack();
}

echo json_encode($result, JSON_THROW_ON_ERROR);
