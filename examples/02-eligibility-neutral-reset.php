<?php

declare(strict_types=1);

// Example 2: a recovery flow that must not reveal whether an account exists (eligibility-neutral policy).
//
//   Input        a subject (for example an HMAC of the email) as the actor id
//   Public call  startFlow(), materialize() only when an account exists, verify(), inspect()
//   Result       the same library answers for a subject with and without an account (for the outcomes shown here)
//   Boundary     the library never learns whether the account exists; you decide whether to call materialize()

use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\DTO\StartedDTO;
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

exampleStep('2. only the subject with an account gets a code (your worker calls materialize)');
$code = $a instanceof StartedDTO ? $service->materialize($a->flowId)->reveal() : '';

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

$service->eraseActor($withAccount);
$service->eraseActor($withoutAccount);
exampleStep('done');
