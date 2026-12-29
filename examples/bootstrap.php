<?php

declare(strict_types=1);

// Shared setup for the examples. It is NOT part of the package API: it only shows what a consumer wires once.
//
//   VERIFICATION_EXAMPLE_DSN       e.g. mysql:host=127.0.0.1;port=3306;dbname=app;charset=utf8mb4  (MariaDB 11.4)
//   VERIFICATION_EXAMPLE_DB_USER / VERIFICATION_EXAMPLE_DB_PASSWORD
//
// Use a scratch database: the examples create the three tables if they are missing, and example 6 purges the old rows of
// every actor. The actor ids are random, so the examples can be re-run.

use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\SharedCommon\Infrastructure\SystemClock;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Service\VerificationServiceInterface;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

// The autoloader of a checkout of this package, or of the project that installed it under vendor/.
foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $exampleAutoload) {
    if (is_file($exampleAutoload)) {
        require_once $exampleAutoload;

        break;
    }
}

/** A key provider for the examples only: production keys come from a secrets manager, generated randomly. */
final class ExampleKeys implements HashKeyProviderInterface
{
    public function currentKeyVersion(): int
    {
        return 1;
    }

    public function masterKey(int $keyVersion): string
    {
        // An unknown version is a configuration fault, and calling again cannot help. Only a key store that did not
        // answer is `new VerificationKeyUnavailableException()`, which tells the caller that a retry can.
        return $keyVersion === 1
            ? str_repeat("\x07", self::MIN_KEY_BYTES)
            : throw VerificationKeyUnavailableException::invalid('The example has no key of this version.');
    }
}

/** A clock the examples can move, so that none of them has to wait. Yours is a SystemClock, the same one everywhere. */
final class ExampleClock implements ClockInterface
{
    private int $movedSeconds = 0;

    public function advance(int $seconds): void
    {
        $this->movedSeconds += $seconds;
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(sprintf('%+d seconds', $this->movedSeconds), $this->getTimezone());
    }

    public function getTimezone(): DateTimeZone
    {
        return new DateTimeZone('UTC');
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

/** Expects `verify` to refuse the code with the ordinary, neutral refusal. Example 1 shows the call itself. */
function exampleRefused(VerificationServiceInterface $service, ActorKey $actor, VerificationPurpose $purpose, string $code, string $what): void
{
    try {
        $service->verify($actor, $purpose, $code);
    } catch (InvalidVerificationCodeException) {
        exampleExpect(true, $what);

        return;
    }

    exampleFail($what);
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

/**
 * Your own transaction (your framework has one like it): any exception of the work rolls everything back and reaches
 * the caller as it is. The library never rolls your transaction back.
 *
 * @template T
 *
 * @param Closure(): T $work
 *
 * @return T
 */
function exampleTransaction(PDO $pdo, Closure $work): mixed
{
    $pdo->beginTransaction();

    try {
        $result = $work();
        $pdo->commit();

        return $result;
    } catch (Throwable $failure) {
        try {
            // After a deadlock the server has already rolled back, and there is no transaction left to end.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } finally {
            throw $failure; // the reason, even when the rollback fails too
        }
    }
}

/** @param list<VerificationPolicy> $policies */
function exampleService(PDO $pdo, array $policies, ?VerificationReadCacheInterface $cache = null, ?IssuanceThrottleInterface $throttle = null, ?ClockInterface $clock = null): VerificationServiceInterface
{
    return VerificationFactory::fromPdo(
        $pdo,
        new VerificationPolicyRegistry($policies),
        new ExampleKeys(),
        $clock ?? new SystemClock(new DateTimeZone('UTC')),
        $throttle,
        cache: $cache,
    );
}

/** @param array<int, int> $issuanceLimits Window in seconds => codes allowed in it. */
function examplePolicy(string $purpose, bool $neutral = false, array $issuanceLimits = VerificationPolicy::DEFAULT_ISSUANCE_LIMITS): VerificationPolicy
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
        issuanceLimits: $issuanceLimits,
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
