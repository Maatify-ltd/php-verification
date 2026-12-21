<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process of RepositoriesTest: locks the scope (customer, 42, email_verification) and prints its id.

use Maatify\Verification\Repository\Pdo\ScopeRepository;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$pdo = IntegrationDatabase::connect();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
$pdo->beginTransaction();

// Tells the parent that this process is about to ask for the lock, so the parent measures its wait from here
// rather than from the moment it spawned a process that may still be starting under load.
$ready = getenv('VERIFICATION_CHILD_READY_FILE');

if (is_string($ready) && $ready !== '') {
    file_put_contents($ready, 'about-to-lock');
}

$scope = (new ScopeRepository($pdo))->lock(
    new ActorKey(new ActorType('customer'), '42'),
    new VerificationPurpose('email_verification'),
    new \DateTimeImmutable('2030-02-02 00:00:00', new \DateTimeZone('UTC')),
);
$pdo->commit();

echo $scope->id;
