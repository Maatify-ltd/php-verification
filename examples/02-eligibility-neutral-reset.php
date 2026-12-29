<?php

declare(strict_types=1);

// Example 2: a recovery flow that must not reveal whether an account exists (eligibility-neutral policy).
//
//   Input        a subject (for example an HMAC of the email) as the actor id
//   Public call  startFlow(), materialize() when an account exists or prepareWithoutCode() when not, verify(), inspect()
//   Result       the same library answers for a subject with and without an account (for the outcomes shown here)
//   Boundary     the library never learns whether the account exists; you decide which of the two commands to call

use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$service = exampleService(examplePdo(), [examplePolicy('password_reset', neutral: true)]);
$purpose = new VerificationPurpose('password_reset');
$withAccount = exampleActor();
$withoutAccount = exampleActor();

exampleStep('1. start the flow for both: no code exists yet');
$a = $service->startFlow($withAccount, $purpose);
$b = $service->startFlow($withoutAccount, $purpose);

if (!$a instanceof StartedDTO || !$b instanceof StartedDTO) {
    exampleFail('both flows must start');
}

exampleExpect(true, 'both are Started');

exampleStep('2. your worker prepares both flows: with a code for the account, without one for the other');
$code = $service->materialize($a->flowId)->reveal();
$service->prepareWithoutCode($b->flowId);
$repeated = 0;

foreach ([$a, $b] as $flow) {
    try {
        $service->prepareWithoutCode($flow->flowId);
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
exampleRefused($service, $withAccount, $purpose, exampleWrong($code), 'refused with an account');
exampleRefused($service, $withoutAccount, $purpose, exampleWrong($code), 'refused without one');

exampleStep('5. another session cannot tell that the code was used: the flow goes on counting, and the used code is refused');
exampleExpect($service->verify($withAccount, $purpose, $code, $a->flowId)->flowId->equals($a->flowId), 'the real code verifies, and only this caller learns it');
exampleRefused($service, $withoutAccount, $purpose, $code, 'the same code is refused for the other subject');
$left = static fn(): array => [$service->latestFlow($withAccount, $purpose)?->flowAttemptsRemaining, $service->latestFlow($withoutAccount, $purpose)?->flowAttemptsRemaining];
exampleExpect($left() === [1, 1], 'both flows have one attempt left');

exampleStep('6. the success is charged to the guess budget too, so the budget of 5 runs out for both at the same attempt');

foreach ([$withAccount, $withoutAccount] as $actor) {
    exampleRefused($service, $actor, $purpose, $code, 'attempt 3 gets the ordinary refusal');
    exampleRefused($service, $actor, $purpose, $code, 'attempt 4 too');
    exampleExpect(!$service->inspect($actor, $purpose)->exhausted, 'one attempt of the budget is left');
    exampleRefused($service, $actor, $purpose, $code, 'attempt 5 takes it');
    exampleExpect($service->inspect($actor, $purpose)->exhausted, 'inspect says that the budget is used up');

    try {
        $service->verify($actor, $purpose, $code);
        exampleFail('an exhausted budget must refuse');
    } catch (VerificationBudgetExhaustedException $refused) {
        exampleExpect($refused->retryAfterSeconds > 0, 'from here on every code is refused, with the time to wait');
    }
}

$service->eraseActor($withAccount);
$service->eraseActor($withoutAccount);
exampleStep('done');
