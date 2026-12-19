<?php

declare(strict_types=1);

// Example 3: consume the code in the SAME database transaction as your own effect (TransactionalConsume).
//
//   Input        the code, and your own work to do atomically with consuming it
//   Public call  verify(..., ConsumeMode::TransactionalConsume), then finalizeConsumption() inside your transaction
//   Result       a ConsumeReservation, then a CacheInvalidationHandle after your commit
//   Boundary     your transaction, your effect, and calling releaseConsumption() only after a CONFIRMED rollback

use Maatify\Verification\Enum\ConsumeMode;
use Maatify\Verification\Value\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$pdo = examplePdo();
$service = exampleService($pdo, [examplePolicy('email_verification')]);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

$issued = $service->issue($actor, $purpose);
$code = $issued instanceof \Maatify\Verification\Result\Issued ? $issued->code->reveal() : '';

exampleStep('1. verify outside any transaction: the flow is reserved, not consumed yet');
$reserved = $service->verify($actor, $purpose, $code, mode: ConsumeMode::TransactionalConsume);
exampleExpect($reserved->isReserved() && $reserved->reservation !== null, 'a reservation was returned');
$reservation = $reserved->reservation ?? throw new LogicException('No reservation.');

exampleStep('2. your transaction: do your effect and finalize together');
$pdo->beginTransaction();
// ... your own writes go here, in the same transaction ...
$handle = $service->finalizeConsumption($reservation);
$pdo->commit();
$handle->invalidate();
exampleExpect($service->inspect($actor, $purpose)->liveFlows === [], 'after your commit the flow is consumed');

exampleStep('3. the other path: your effect failed and you CONFIRMED the rollback, so give the code back');
$other = exampleActor();
$again = $service->issue($other, $purpose);
$code2 = $again instanceof \Maatify\Verification\Result\Issued ? $again->code->reveal() : '';
$second = $service->verify($other, $purpose, $code2, mode: ConsumeMode::TransactionalConsume);
$pdo->beginTransaction();
$pdo->rollBack(); // your effect failed: nothing of yours was committed
exampleExpect($service->releaseConsumption($second->reservation ?? throw new LogicException('No reservation.')), 'the flow is active again');
exampleExpect(!$service->verify($other, $purpose, $code2)->isReserved(), 'the same code still works, consumed immediately this time');
$service->eraseActor($other);

$service->eraseActor($actor);
exampleStep('done');
