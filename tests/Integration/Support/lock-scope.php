<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process of RepositoriesTest: locks the scope (customer, 42, email_verification) and prints its id.

use Maatify\Verification\Persistence\ScopeRepository;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$pdo = IntegrationDatabase::connect();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
$pdo->beginTransaction();
$scope = (new ScopeRepository($pdo))->lock(
    new ActorKey(new ActorType('customer'), '42'),
    new VerificationPurpose('email_verification'),
    new \DateTimeImmutable('2030-02-02 00:00:00', new \DateTimeZone('UTC')),
);
$pdo->commit();

echo $scope->id;
