<?php

declare(strict_types=1);

// Example 7: a link with a token (CodeKindEnum::Token) instead of a code the user types.
//
//   Input        actor + purpose, then the token and your own reference to the actor, as the link brought them back
//   Public call  issue(), verify(): the same two calls, only the policy differs
//   Result       IssuedDTO whose code is a URL-safe token, a VerificationSuccessDTO or a library exception
//   Boundary     you build, send and read the link. Call verify() when the user confirms on your page (a POST), not when
//                the link is opened: mail scanners and previews open links too, and a token works once

use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

require __DIR__ . '/bootstrap.php';

$actor = exampleActor();
$purpose = new VerificationPurpose('email_link');
$service = exampleService(examplePdo(), [new VerificationPolicy(
    actorType: $actor->type,
    purpose: $purpose,
    codeKind: CodeKindEnum::Token,
    codeLength: 32, // random bytes, 43 characters in the link
    ttlSeconds: 3600,
    maxAttempts: 5,
    verificationFailureBudget: 10,
    failureBudgetWindowSeconds: 3600,
    resendCooldownSchedule: [60],
    resendCooldownWindowSeconds: 3600,
)]);

exampleStep('1. issue a token and send your own link');
$issued = $service->issue($actor, $purpose);

if (!$issued instanceof IssuedDTO) {
    exampleFail('a token must be issued');
}

$token = $issued->code->reveal();
exampleExpect(preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) === 1, 'a token was issued, and it needs no encoding in a URL');
$link = 'https://app.example.com/confirm?' . http_build_query(['user' => $actor->id, 'token' => $token]);

exampleStep('2. the user confirmed on the page behind the link');
parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
$user = $query['user'] ?? null;
$typed = $query['token'] ?? null;

if (!is_string($user) || !is_string($typed)) {
    exampleFail('a link without its parts is refused before the library is called');
}

$returning = new ActorKey(new ActorType('customer'), $user); // verify() needs the actor too, not only the token
exampleRefused($service, $returning, $purpose, substr($typed, 0, -1), 'a link that was cut short is refused');
exampleRefused($service, exampleActor(), $purpose, $typed, 'the token of one actor is refused for another');
exampleExpect($service->verify($returning, $purpose, $typed)->flowId->equals($issued->code->flowId), 'the token verifies');
exampleRefused($service, $returning, $purpose, $typed, 'opening the link again does not verify twice');

$service->eraseActor($actor);
exampleStep('done');
