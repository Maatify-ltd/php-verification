<?php

declare(strict_types=1);

// Example 1: issue a one-time code, refuse a wrong one, send a new one, accept it (ImmediateConsume, the default), and
// erase the actor.
//
//   Input        actor + purpose, then the code the user typed
//   Public call  issue(), inspect(), verify(), latestFlow(), eraseActor()
//   Result       IssuedDTO | CooldownActiveDTO | AlreadyActiveDTO, a FlowViewDTO, a VerificationSuccessDTO or a library
//                exception, a LatestFlowDTO, an ErasureReportDTO
//   Boundary     delivering the code (email/SMS) and acting on the success are yours

use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$clock = new ExampleClock();
$service = exampleService(examplePdo(), [examplePolicy('email_verification')], clock: $clock);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

exampleStep('1. issue a code');
$issued = $service->issue($actor, $purpose);

if (!$issued instanceof IssuedDTO) {
    exampleFail('a code must be issued');
}

$firstCode = $issued->code->reveal(); // deliver it yourself
exampleExpect(strlen($firstCode) === 6, 'a code was issued');

exampleStep('2. asking again too soon is a result, not an error');
$tooSoon = $service->issue($actor, $purpose);

if (!$tooSoon instanceof CooldownActiveDTO) {
    exampleFail('a second code must wait');
}

exampleExpect($tooSoon->retryAfterSeconds > 0, 'CooldownActiveDTO carries retryAfterSeconds');

exampleStep('3. inspect for display');
$view = $service->inspect($actor, $purpose);
exampleExpect(count($view->liveFlows) === 1 && $view->liveFlows[0]->flowAttemptsRemaining === 3, 'one live flow with 3 attempts left');
exampleExpect($view->nextStartAllowedAt !== null, 'nextStartAllowedAt says when the wait for a new code ends');

exampleStep('4. a wrong code is refused and costs the flow an attempt');

try {
    $service->verify($actor, $purpose, exampleWrong($firstCode));
    exampleFail('a wrong code must be refused');
} catch (InvalidVerificationCodeException) {
    // The other refusals have their own exceptions: the code expired, the attempts or the guess budget ran out.
    exampleExpect($service->inspect($actor, $purpose)->liveFlows[0]->flowAttemptsRemaining === 2, 'an attempt was charged');
}

exampleStep('5. "send it again", once the wait is over');
$clock->advance($tooSoon->retryAfterSeconds);
exampleExpect($service->issue($actor, $purpose, IssueModeEnum::OnlyIfNoActive) instanceof AlreadyActiveDTO, 'OnlyIfNoActive keeps the code that is still valid and issues nothing');
$again = $service->issue($actor, $purpose);

if (!$again instanceof IssuedDTO) {
    exampleFail('the default must issue a new code');
}

$code = $again->code->reveal();
exampleExpect(!$again->code->flowId->equals($issued->code->flowId), 'the default replaces it: a new flow with a new code');

exampleStep('6. only the new code verifies, and only once');

if ($firstCode !== $code) { // two random codes are the same number once in a million
    exampleRefused($service, $actor, $purpose, $firstCode, 'the replaced code is refused');
}

$success = $service->verify($actor, $purpose, $code);
exampleExpect(!$success->isReserved(), 'verified and consumed');
exampleRefused($service, $actor, $purpose, $code, 'the same code cannot be used twice');

exampleStep('7. latestFlow still shows attempts remaining after the flow ends; inspect shows no live flow');
$latest = $service->latestFlow($actor, $purpose);
exampleExpect($service->inspect($actor, $purpose)->liveFlows === [], 'no live flow is left to inspect');
exampleExpect($latest !== null && !$latest->live && $latest->flowAttemptsRemaining > 0 && !$latest->exhausted, 'it ended with attempts left, so it did not run out of them');

exampleStep('8. the account is deleted: erase everything about the actor');
$report = $service->eraseActor($actor);
exampleExpect($report->isComplete(), 'isComplete() is the proof: when it is false, read each component and run it again');
exampleExpect($service->latestFlow($actor, $purpose) === null, 'nothing about the actor is left');

exampleStep('done');
