<?php

declare(strict_types=1);

// Shared setup for the examples. It is NOT part of the package API: it only shows what a consumer wires once.
//
//   VERIFICATION_EXAMPLE_DSN       e.g. mysql:host=127.0.0.1;port=3306;dbname=app;charset=utf8mb4  (MariaDB 11.4)
//   VERIFICATION_EXAMPLE_DB_USER / VERIFICATION_EXAMPLE_DB_PASSWORD
//
// The examples create the three tables if they are missing and use a random actor id, so they can be re-run.

use Maatify\SharedCommon\Infrastructure\SystemClock;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

require_once __DIR__ . '/../vendor/autoload.php';

/** A key provider for the examples only: production keys come from a secrets manager, generated randomly. */
final class ExampleKeys implements HashKeyProviderInterface
{
    public function currentKeyVersion(): int
    {
        return 1;
    }

    public function masterKey(int $keyVersion): string
    {
        return $keyVersion === 1 ? str_repeat("\x07", self::MIN_KEY_BYTES) : throw new VerificationKeyUnavailableException();
    }
}

function exampleStep(string $text): void
{
    echo $text . PHP_EOL;
}

function exampleFail(string $what): never
{
    fwrite(STDERR, 'EXAMPLE FAILED: ' . $what . PHP_EOL);
    exit(1);
}

function exampleExpect(bool $condition, string $what): void
{
    if (!$condition) {
        exampleFail($what);
    }

    echo '  ok: ' . $what . PHP_EOL;
}

function examplePdo(): PDO
{
    $dsn = getenv('VERIFICATION_EXAMPLE_DSN');

    if (!is_string($dsn) || $dsn === '') {
        fwrite(STDERR, 'Set VERIFICATION_EXAMPLE_DSN (MariaDB 11.4), VERIFICATION_EXAMPLE_DB_USER and VERIFICATION_EXAMPLE_DB_PASSWORD.' . PHP_EOL);
        exit(2);
    }

    $pdo = new PDO($dsn, (string) getenv('VERIFICATION_EXAMPLE_DB_USER'), (string) getenv('VERIFICATION_EXAMPLE_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $exists = $pdo->query("SHOW TABLES LIKE 'maa\\_verification\\_scopes'");

    if ($exists === false || $exists->fetchColumn() === false) {
        $pdo->exec((string) file_get_contents(__DIR__ . '/../schema/001_verification_tables.sql'));
    }

    return $pdo;
}

/** @param list<VerificationPolicy> $policies */
function exampleService(PDO $pdo, array $policies, ?\Maatify\Verification\Contract\VerificationReadCacheInterface $cache = null, ?\Maatify\Verification\Contract\IssuanceThrottleInterface $throttle = null): CoreVerificationService
{
    return VerificationFactory::fromPdo(
        $pdo,
        new VerificationPolicyRegistry($policies),
        new ExampleKeys(),
        new SystemClock(new DateTimeZone('UTC')),
        $throttle,
        cache: $cache,
    );
}

function examplePolicy(string $purpose, bool $neutral = false): VerificationPolicy
{
    return new VerificationPolicy(
        actorType: new ActorType('customer'),
        purpose: new VerificationPurpose($purpose),
        codeKind: CodeKindEnum::Otp,
        codeLength: 6,
        ttlSeconds: 600,
        maxAttempts: 3,
        verificationFailureBudget: 5,
        failureBudgetWindowSeconds: 3600,
        resendCooldownSchedule: [60, 120],
        resendCooldownWindowSeconds: 3600,
        maxReleasesPerWindow: $neutral ? 0 : 3,
        eligibilityNeutral: $neutral,
    );
}

function exampleActor(): ActorKey
{
    return new ActorKey(new ActorType('customer'), 'example-' . bin2hex(random_bytes(6)));
}

function exampleWrong(string $code): string
{
    return $code === '000000' ? '000001' : '000000';
}
