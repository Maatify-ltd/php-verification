<?php

declare(strict_types=1);

// Example 3: consume the code in the SAME database transaction as your own effect (TransactionalConsume).
//
//   Input        the code, and your own work to do atomically with consuming it
//   Public call  verify(..., ConsumeModeEnum::TransactionalConsume), then finalizeConsumption() inside your transaction
//   Result       a ConsumeReservation, then a CacheInvalidationHandleInterface to call after your commit
//   Boundary     your transaction, your effect, and calling releaseConsumption() only after a CONFIRMED rollback
//
// The "effect" here is a row in a temporary table on the same connection (a stand-in for your own write, for
// example setting a password), so the example can show that the effect and the consumption commit or roll back together.

use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$pdo = examplePdo();
$service = exampleService($pdo, [examplePolicy('email_verification')]);
$purpose = new VerificationPurpose('email_verification');
$pdo->exec('CREATE TEMPORARY TABLE example_effect (note VARCHAR(40) NOT NULL) ENGINE=InnoDB');

$effects = static function () use ($pdo): int {
    $statement = $pdo->query('SELECT COUNT(*) FROM example_effect');

    return $statement === false ? -1 : (int) $statement->fetchColumn();
};

/** A fresh actor with an issued code and a reservation for it. */
$reserve = static function () use ($service, $purpose): array {
    $actor = exampleActor();
    $issued = $service->issue($actor, $purpose);
    $code = $issued instanceof IssuedDTO ? $issued->code->reveal() : '';
    $reservation = $service->verify($actor, $purpose, $code, mode: ConsumeModeEnum::TransactionalConsume)->reservation;

    if ($reservation === null) {
        exampleFail('TransactionalConsume always returns a reservation; only ImmediateConsume returns none');
    }

    return [$actor, $code, $reservation];
};

$liveFlows = static fn(ActorKey $actor): int => count($service->inspect($actor, $purpose)->liveFlows);

exampleStep('1. commit: your effect and the consumption become permanent together');
[$actor, , $reservation] = $reserve();
exampleExpect($liveFlows($actor) === 1, 'after verify the flow is reserved, not consumed');
$pdo->beginTransaction();
$pdo->exec("INSERT INTO example_effect (note) VALUES ('password changed')");
$handle = $service->finalizeConsumption($reservation);
$pdo->commit();
$handle->invalidate();
exampleExpect($effects() === 1 && $liveFlows($actor) === 0, 'the effect exists and the flow is consumed');
$service->eraseActor($actor);

exampleStep('2. your effect failed BEFORE finalizing: roll back, confirm it, then give the code back');
[$actor, $code, $reservation] = $reserve();
$pdo->beginTransaction();
$pdo->exec("INSERT INTO example_effect (note) VALUES ('this one fails')");
$pdo->rollBack();
exampleExpect($effects() === 1, 'the failed effect left nothing behind');
exampleExpect($service->releaseConsumption($reservation), 'releaseConsumption restored the flow to active');
exampleExpect(!$service->verify($actor, $purpose, $code)->isReserved(), 'the same code still works');
$service->eraseActor($actor);

exampleStep('3. the commit failed AFTER a successful in-transaction finalize: the consumption rolled back with your effect');
[$actor, $code, $reservation] = $reserve();
$pdo->beginTransaction();
$pdo->exec("INSERT INTO example_effect (note) VALUES ('rolled back with the finalize')");
$service->finalizeConsumption($reservation);
$pdo->rollBack(); // in real code: the commit threw, and you confirmed the transaction did not commit
exampleExpect($effects() === 1, 'the effect is gone');
exampleExpect($liveFlows($actor) === 1, 'the flow was NOT consumed: finalize rolled back with the effect');
exampleExpect($service->releaseConsumption($reservation), 'after the confirmed rollback releaseConsumption gives the code back');
exampleExpect(!$service->verify($actor, $purpose, $code)->isReserved(), 'the same code still works');
$service->eraseActor($actor);

exampleStep('done');
