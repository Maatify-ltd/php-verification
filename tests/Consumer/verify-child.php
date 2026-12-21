<?php

declare(strict_types=1);

// Child process of the Consumer Verification Harness: verifies one code through the installed package's public API
// and reports the outcome by exit status (0 verified, 3 refused as an invalid code, 4 anything else). It waits for a
// start file so that two children begin the same verification at the same moment.
//
//   php verify-child.php <ready-file> <go-file> <purpose> <actor-id> <code>

use Maatify\SharedCommon\Infrastructure\SystemClock;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

require getcwd() . '/vendor/autoload.php';

$arguments = [];
$received = $_SERVER['argv'] ?? [];

foreach (is_array($received) ? $received : [] as $argument) {
    $arguments[] = is_string($argument) ? $argument : '';
}

if (count($arguments) !== 6) {
    fwrite(STDERR, 'usage: verify-child.php <ready-file> <go-file> <purpose> <actor-id> <code>' . PHP_EOL);
    exit(64);
}

[, $ready, $go, $purposeName, $actorId, $code] = $arguments;

$pdo = new PDO((string) getenv('VERIFICATION_INTEGRATION_DB_DSN'), (string) getenv('VERIFICATION_INTEGRATION_DB_USER'), (string) getenv('VERIFICATION_INTEGRATION_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$keys = new class implements HashKeyProviderInterface {
    public function currentKeyVersion(): int
    {
        return 1;
    }

    public function masterKey(int $keyVersion): string
    {
        return str_repeat("\x01", self::MIN_KEY_BYTES);
    }
};
$purpose = new VerificationPurpose($purposeName);
$policy = new VerificationPolicy(
    actorType: new ActorType('customer'),
    purpose: $purpose,
    codeKind: CodeKindEnum::Otp,
    codeLength: 6,
    ttlSeconds: 600,
    maxAttempts: 5,
    verificationFailureBudget: 10,
    failureBudgetWindowSeconds: 3600,
    resendCooldownSchedule: [60, 120, 300],
    resendCooldownWindowSeconds: 3600,
);
$service = VerificationFactory::fromPdo($pdo, new VerificationPolicyRegistry([$policy]), $keys, new SystemClock(new DateTimeZone('UTC')));

file_put_contents($ready, '1');
$deadline = microtime(true) + 30.0;

while (!is_file($go) && microtime(true) < $deadline) {
    usleep(1000);
}

$status = 4;

try {
    $service->verify(new ActorKey(new ActorType('customer'), $actorId), $purpose, $code);
    $status = 0;
} catch (Throwable $failure) {
    if ($failure instanceof InvalidVerificationCodeException) {
        $status = 3;
    } else {
        fwrite(STDERR, $failure::class . ': ' . $failure->getMessage() . PHP_EOL);
    }
}

exit($status);
