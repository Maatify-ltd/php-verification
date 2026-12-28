<?php

declare(strict_types=1);

// Example 6: take back a code whose delivery failed, then the purge a scheduler of yours runs.
//
//   Input        the IssuedCode you could not deliver; a retention in seconds for the purge
//   Public call  releaseIssuance(); VerificationFactory::purgeFromPdo()->run()
//   Result       true or false (released or not), then a PurgeReportDTO with the counts of the run
//   Boundary     release only after a CONFIRMED delivery failure; you schedule the purge and choose its retention
//
// The purge works on every actor of the tables, so run this on a scratch database.

use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\SharedCommon\Infrastructure\SystemClock;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\RetentionTooShortException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

/** A clock three days behind, only to leave an old flow for the purge to find. */
final class ExampleOldClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('-3 days', $this->getTimezone());
    }

    public function getTimezone(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }
}

$pdo = examplePdo();
$policy = examplePolicy('email_verification');
$registry = new VerificationPolicyRegistry([$policy]);
$service = exampleService($pdo, [$policy]);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

exampleStep('1. the delivery failed for certain, so the issuance is released');
$outcome = $service->issue($actor, $purpose);

if (!$outcome instanceof IssuedDTO) {
    exampleExpect(false, 'a code was issued');
    exit(1);
}

exampleExpect($service->releaseIssuance($outcome->code), 'released: the flow ended and its code is dead');
exampleExpect(!$service->releaseIssuance($outcome->code), 'releasing it again releases nothing and says so');

try {
    $service->verify($actor, $purpose, $outcome->code->reveal());
    exampleExpect(false, 'a released code must be refused');
} catch (InvalidVerificationCodeException) {
    exampleExpect(true, 'the released code is refused');
}

exampleStep('2. a release never removes the shortest wait between two codes');
exampleExpect($service->issue($actor, $purpose) instanceof CooldownActiveDTO, 'CooldownActiveDTO carries retryAfterSeconds');

exampleStep('3. the purge: what your scheduled job runs');
$old = exampleActor();
VerificationFactory::fromPdo($pdo, $registry, new ExampleKeys(), new ExampleOldClock())->issue($old, $purpose);

$purge = VerificationFactory::purgeFromPdo($pdo, $registry, new SystemClock(new DateTimeZone('UTC')));

try {
    $purge->run($purge->minimumRetentionSeconds() - 1);
    exampleExpect(false, 'a retention below the minimum must be refused');
} catch (RetentionTooShortException) {
    exampleExpect(true, 'a retention shorter than the longest window your policies count over is refused');
}

$report = $purge->run(max(86400, $purge->minimumRetentionSeconds()));
exampleExpect($report->flowsExpired >= 1 && $report->flowsDeleted >= 1 && $report->codesDeleted >= 1, 'the old flow was ended, then deleted with its code');
exampleExpect($service->latestFlow($old, $purpose) === null, 'nothing is on record for that actor any more');
exampleExpect($service->latestFlow($actor, $purpose) !== null, 'the recent flow is inside the retention and stays');

$service->eraseActor($actor);
exampleStep('done');
