<?php

declare(strict_types=1);

// Example 1: issue a one-time code, refuse a wrong one, accept the right one (ImmediateConsume, the default).
//
//   Input        actor + purpose, then the code the user typed
//   Public call  issue(), inspect(), verify(), latestFlow()
//   Result       IssuedDTO | CooldownActiveDTO, a FlowViewDTO, a LatestFlowDTO, a VerificationSuccessDTO or a library exception
//   Boundary     delivering the code (email/SMS) and acting on the success are yours

use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$service = exampleService(examplePdo(), [examplePolicy('email_verification')]);
$actor = exampleActor();
$purpose = new VerificationPurpose('email_verification');

exampleStep('1. issue a code');
$outcome = $service->issue($actor, $purpose);
exampleExpect($outcome instanceof IssuedDTO, 'a code was issued; deliver $outcome->code->reveal() yourself');
$code = $outcome instanceof IssuedDTO ? $outcome->code->reveal() : '';

exampleStep('2. asking again too soon is a result, not an error');
exampleExpect($service->issue($actor, $purpose) instanceof CooldownActiveDTO, 'CooldownActive carries retryAfterSeconds');

exampleStep('3. inspect for display');
$view = $service->inspect($actor, $purpose);
exampleExpect(count($view->liveFlows) === 1 && $view->liveFlows[0]->flowAttemptsRemaining === 3, 'one live flow with 3 attempts left');

exampleStep('4. a wrong code is refused: the flow loses an attempt and the shared budget counts a failure');

try {
    $service->verify($actor, $purpose, exampleWrong($code));
    exampleExpect(false, 'a wrong code must be refused');
} catch (InvalidVerificationCodeException) {
    exampleExpect($service->inspect($actor, $purpose)->liveFlows[0]->flowAttemptsRemaining === 2, 'an attempt was charged');
}

exampleStep('5. the right code verifies once');
$success = $service->verify($actor, $purpose, $code);
exampleExpect(!$success->isReserved(), 'verified and consumed');

try {
    $service->verify($actor, $purpose, $code);
    exampleExpect(false, 'a used code must be refused');
} catch (InvalidVerificationCodeException) {
    exampleExpect(true, 'the same code cannot be used twice');
}

exampleStep('6. latestFlow still shows attempts remaining after the flow ends; inspect shows no live flow');
$latest = $service->latestFlow($actor, $purpose);
exampleExpect($service->inspect($actor, $purpose)->liveFlows === [], 'no live flow is left to inspect');
exampleExpect($latest !== null && !$latest->live && $latest->flowAttemptsRemaining === 2 && !$latest->exhausted, 'it ended with 2 attempts left, so it did not run out of them');

$service->eraseActor($actor);
exampleStep('done');
