<?php

declare(strict_types=1);

// Example 2: a recovery flow that must not reveal whether an account exists (eligibility-neutral policy).
//
//   Input        a subject (for example an HMAC of the email) as the actor id
//   Public call  startFlow(), materialize() when an account exists or prepareWithoutCode() when not, verify(), inspect()
//   Result       the same library answers for a subject with and without an account (for the outcomes shown here)
//   Boundary     the library never learns whether the account exists; you decide which of the two commands to call

use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$service = exampleService(examplePdo(), [examplePolicy('password_reset', neutral: true)]);
$purpose = new VerificationPurpose('password_reset');
$withAccount = exampleActor();
$withoutAccount = exampleActor();

exampleStep('1. start the flow for both: no code exists yet');
$a = $service->startFlow($withAccount, $purpose);
$b = $service->startFlow($withoutAccount, $purpose);
exampleExpect($a instanceof StartedDTO && $b instanceof StartedDTO, 'both are Started');

exampleStep('2. your worker prepares both flows: with a code for the account, without one for the other');
$code = $a instanceof StartedDTO ? $service->materialize($a->flowId)->reveal() : '';

if ($b instanceof StartedDTO) {
    $service->prepareWithoutCode($b->flowId);
}

$repeated = 0;

foreach ([$a, $b] as $flow) {
    try {
        if ($flow instanceof StartedDTO) {
            $service->prepareWithoutCode($flow->flowId);
        }
    } catch (FlowAlreadyMaterializedException) {
        ++$repeated;
    }
}

exampleExpect($repeated === 2, 'a worker that runs again gets the same answer for both');

exampleStep('3. the views are the same shape');
$va = $service->inspect($withAccount, $purpose);
$vb = $service->inspect($withoutAccount, $purpose);
exampleExpect(
    $va->liveFlows[0]->flowAttemptsRemaining === $vb->liveFlows[0]->flowAttemptsRemaining && $va->exhausted === $vb->exhausted,
    'inspect does not reveal which one has a code',
);

exampleStep('4. a wrong code is refused identically for both');
$refused = 0;

foreach ([[$withAccount, $a], [$withoutAccount, $b]] as [$actor, $flow]) {
    try {
        $service->verify($actor, $purpose, exampleWrong($code), $flow instanceof StartedDTO ? $flow->flowId : null);
    } catch (InvalidVerificationCodeException) {
        ++$refused;
    }
}

exampleExpect($refused === 2, 'both refusals are InvalidVerificationCodeException');
exampleExpect($service->verify($withAccount, $purpose, $code, $a instanceof StartedDTO ? $a->flowId : null)->flowId->value > 0, 'the real code verifies');

exampleStep('5. another session cannot tell that the code was used: the flow goes on counting, and the used code is refused');
$leftAfter = static function (ActorKey $actor) use ($service, $purpose, $code): ?int {
    try {
        $service->verify($actor, $purpose, $code);
        exampleExpect(false, 'a used code must be refused');
    } catch (InvalidVerificationCodeException) {
        // The ordinary refusal: it does not say that the code was used.
    }

    return $service->latestFlow($actor, $purpose)?->flowAttemptsRemaining;
};
$leftAfter($withoutAccount); // the attempt that has just succeeded for the other subject
$left = $leftAfter($withAccount);
exampleExpect($left !== null && $left === $leftAfter($withoutAccount), 'the used code is refused and both flows have the same attempts left');
exampleExpect(
    $service->inspect($withAccount, $purpose)->exhausted === $service->inspect($withoutAccount, $purpose)->exhausted,
    'the success is charged to the guess budget like any attempt, so the budget does not tell either',
);

$service->eraseActor($withAccount);
$service->eraseActor($withoutAccount);
exampleStep('done');
