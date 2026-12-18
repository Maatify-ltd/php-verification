<?php

declare(strict_types=1);

// Consumer Verification Harness, installation-boundary and public-contract stage (P0, P1).
//
// Runs in a clean consumer project that installed maatify/php-verification as a
// Composer dependency (scripts/verify-consumer.sh). Only the Composer
// autoloader is used; nothing is required from the package's src/, autoload-dev
// or test bootstrap. It proves the installation boundary, the real database
// boundary, and that the public contract (interfaces, value objects, policy,
// exceptions) loads through the production autoloader and can be consumed and
// implemented from outside the package. No engine exists yet: nothing here is
// evidence of a behavioral workflow (flows, storage, cooldown, budget); that
// workflow is added with the core engine (P3).

use Composer\InstalledVersions;

function refuse(string $reason): never
{
    fwrite(STDERR, 'Refusing to run the consumer harness: ' . $reason . '.' . PHP_EOL);
    exit(2);
}

function check(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
    echo 'ok   ' . $label . PHP_EOL;
}

// Destructive-run guard (self-contained): loopback host, fixed database and
// user, and the per-run marker database created by scripts/with-integration-db.sh.
$dsn = (string) getenv('VERIFICATION_INTEGRATION_DB_DSN');
$user = (string) getenv('VERIFICATION_INTEGRATION_DB_USER');
$token = (string) getenv('VERIFICATION_INTEGRATION_RUN_TOKEN');

// Exactly one canonical DSN shape, so the validated fields are the fields PDO uses
// (no duplicate keys, unix_socket, extra parameters or reordering).
if (preg_match('/\Amysql:host=(127\.0\.0\.1|::1|localhost);port=([0-9]{1,5});dbname=verification_integration;charset=utf8mb4\z/D', $dsn, $parts) !== 1) {
    refuse('the DSN is not the single canonical loopback shape mysql:host=<loopback>;port=<port>;dbname=verification_integration;charset=utf8mb4');
}
if ((int) $parts[2] < 1 || (int) $parts[2] > 65535) {
    refuse('the DSN port is out of range');
}
if ($user !== 'verification_it') {
    refuse('the user is not verification_it');
}
if (preg_match('/^[0-9a-f]{16}$/', $token) !== 1) {
    refuse('VERIFICATION_INTEGRATION_RUN_TOKEN is missing or malformed');
}

$pdo = new PDO($dsn, $user, (string) getenv('VERIFICATION_INTEGRATION_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$marker = $pdo->query('SHOW DATABASES');
$databases = $marker === false ? [] : $marker->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('maatify_it_' . $token, $databases, true)) {
    refuse('the run marker database is absent, so this is not the disposable instance of this run');
}

// The harness runs from the consumer project root.
require getcwd() . '/vendor/autoload.php';

$package = 'maatify/php-verification';
check(InstalledVersions::isInstalled($package), 'package installed through Composer as a dependency');
check(!in_array($package, [InstalledVersions::getRootPackage()['name']], true), 'consumer root is separate from the package root');

$path = InstalledVersions::getInstallPath($package);
check(is_string($path) && is_file($path . '/composer.json'), 'package artifact is present in vendor/');
foreach (['maatify/exceptions', 'maatify/php-persistence', 'maatify/shared-common', 'psr/log'] as $dependency) {
    check(InstalledVersions::isInstalled($dependency), 'declared dependency resolved: ' . $dependency);
}

foreach (['AGENTS.md', '.agents', '.claude', 'docs/php-engineering-standards', 'docs/decisions'] as $governance) {
    check(is_string($path) && !file_exists($path . '/' . $governance), 'repository-only governance asset absent from artifact: ' . $governance);
}
check(is_string($path) && is_dir($path . '/schema'), 'schema/ install assets ship with the artifact');

check(!class_exists('Maatify\\Verification\\Tests\\Support\\ProcessRunner', true), 'package autoload-dev is not available to the consumer');

$versionStatement = $pdo->query('SELECT VERSION()');
$version = $versionStatement === false ? '' : (string) $versionStatement->fetchColumn();
check(str_starts_with($version, '11.4.'), 'real database boundary reachable: MariaDB ' . $version);

// ---- Public contract consumed from outside the package (P1) -------------------------------------

use Maatify\Verification\Contract\ErasableIssuanceThrottleInterface;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Enum\CodeKind;
use Maatify\Verification\Enum\FlowState;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Policy\VerificationPolicy;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Result\IssuedCode;
use Maatify\Verification\Exception\ActorTypeRequiredException;
use Maatify\Verification\Value\ActorKey;
use Maatify\Verification\Value\ActorKeyFactory;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\FlowId;
use Maatify\Verification\Value\VerificationPurpose;
use Maatify\Verification\VerificationServiceInterface;

foreach ([
    VerificationServiceInterface::class,
    IssuanceThrottleInterface::class,
    ErasableIssuanceThrottleInterface::class,
    HashKeyProviderInterface::class,
    ActorKey::class,
    VerificationPolicy::class,
    IssuedCode::class,
    FlowState::class,
] as $contractType) {
    $reflection = new ReflectionClass($contractType);
    check(
        is_string($path) && str_starts_with((string) $reflection->getFileName(), realpath($path) . '/src/'),
        'contract type loads from the installed package through the production autoloader: ' . $reflection->getShortName(),
    );
}
check(count((new ReflectionClass(VerificationServiceInterface::class))->getMethods()) === 10, 'the service exposes the ten operations');

// A consumer-supplied throttle and key provider implement the published interfaces.
$throttle = new class implements ErasableIssuanceThrottleInterface {
    public int $erased = 0;

    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
    {
        throw new VerificationRateLimitedException(30);
    }

    public function eraseActor(ActorType $actorType, string $actorId): void
    {
        ++$this->erased;
    }
};
$keys = new class implements HashKeyProviderInterface {
    public function currentKeyVersion(): int
    {
        return 1;
    }

    public function masterKey(int $keyVersion): string
    {
        return $keyVersion === 1 ? str_repeat("\x01", self::MIN_KEY_BYTES) : throw new VerificationKeyUnavailableException();
    }
};

$actor = new ActorKey(new ActorType('customer'), '42');
$purpose = new VerificationPurpose('email_verification');
try {
    $throttle->assertAllowed($actor->type, $actor->id, $purpose);
    check(false, 'a refusing throttle throws');
} catch (VerificationExceptionInterface $refusal) {
    check(
        $refusal instanceof VerificationRateLimitedException && $refusal->retryAfterSeconds === 30
            && $refusal->getHttpStatus() === 429,
        'a throttle refusal is a library exception carrying retryAfterSeconds and its HTTP status',
    );
}
$throttle->eraseActor($actor->type, $actor->id);
check($throttle->erased === 1 && strlen($keys->masterKey($keys->currentKeyVersion())) === 32, 'consumer implementations of the extension points run');
try {
    $keys->masterKey(2);
    check(false, 'a withdrawn key version throws');
} catch (VerificationKeyUnavailableException $unavailable) {
    check($unavailable->getHttpStatus() === 503 && !$unavailable->isSafe(), 'an unavailable key is an infrastructure exception');
}

// Policy and registry fail closed.
$policy = new VerificationPolicy(
    actorType: $actor->type,
    purpose: $purpose,
    codeKind: CodeKind::Otp,
    codeLength: 6,
    ttlSeconds: 600,
    maxAttempts: 5,
    verificationFailureBudget: 10,
    failureBudgetWindowSeconds: 3600,
    resendCooldownSchedule: [60, 120, 300],
    resendCooldownWindowSeconds: 3600,
);
$registry = new VerificationPolicyRegistry([$policy]);
check($registry->get($actor->type, $purpose) === $policy, 'a registered policy resolves by actor type and purpose');
try {
    $registry->get(new ActorType('operator'), $purpose);
    check(false, 'an unregistered pair fails closed');
} catch (PolicyNotRegisteredException) {
    check(true, 'an unregistered pair fails closed');
}
try {
    new VerificationPolicy($actor->type, $purpose, CodeKind::Otp, 6, 600, 5, 10, 3600, [60, 120, 300], 30);
    check(false, 'a policy with a cooldown window shorter than its ladder is refused');
} catch (InvalidPolicyException) {
    check(true, 'a policy with a cooldown window shorter than its ladder is refused');
}

// The optional default actor type resolves to an explicit key; with none it fails closed.
check((new ActorKeyFactory(new ActorType('customer')))->make('42')->canonical() === 'v1:8:customer:2:42', 'a default actor type resolves to an explicit actor key');
try {
    (new ActorKeyFactory())->make('42');
    check(false, 'no actor type and no default fails closed');
} catch (ActorTypeRequiredException) {
    check(true, 'no actor type and no default fails closed');
}

// A raw code never leaves an issued code through serialization.
$issued = new IssuedCode(new FlowId(1), '123456', CodeKind::Otp, new DateTimeImmutable('2030-01-01T00:00:00+00:00'), 'fp');
try {
    serialize($issued);
    check(false, 'an issued code cannot be serialized');
} catch (LogicException) {
    check(true, 'an issued code cannot be serialized');
}
check($issued->reveal() === '123456', 'the raw code is reachable only through reveal()');

// ---- Schema installed and used from the installed artifact (P2) -----------------------------------
// This proves the shipped SQL applies on the real database the way a host applies it, and that the
// database enforces its live-slot rule. The internal repositories are not consumed from outside the package.
// It is not behavioral evidence for any operation.

$schemaFile = (is_string($path) ? $path : '') . '/schema/001_verification_tables.sql';
check(is_file($schemaFile), 'the schema file ships with the artifact');

$tables = ['maa_verification_codes', 'maa_verification_issuance_ledger', 'maa_verification_scopes'];
$dropAll = static function () use ($pdo, $tables): void {
    foreach ($tables as $table) {
        $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
};
$dropAll();

try {
    $pdo->exec((string) file_get_contents($schemaFile));
    $present = $pdo->query("SHOW TABLES LIKE 'maa\\_verification\\_%'");
    $found = $present === false ? [] : $present->fetchAll(PDO::FETCH_COLUMN);
    sort($found);
    check($found === $tables, 'the installed schema creates exactly the three tables');

    $pdo->exec("INSERT INTO `maa_verification_scopes` (`actor_type`, `actor_id`, `purpose`, `created_at`) VALUES ('customer', '42', 'email_verification', '2030-01-01 00:00:00.000000')");
    $liveFlow = "INSERT INTO `maa_verification_issuance_ledger` (`scope_id`, `state`, `active_slot`, `created_at`, `expires_at`, `max_attempts`) VALUES (1, 'open', 1, '2030-01-01 00:00:00.000000', '2030-01-01 00:10:00.000000', 5)";
    $pdo->exec($liveFlow);
    check(true, 'a flow is stored open and holds the live slot');

    try {
        $pdo->exec($liveFlow);
        check(false, 'a second live flow for one scope is refused by the database');
    } catch (PDOException $exception) {
        check(($exception->errorInfo[1] ?? null) === 1062, 'a second live flow for one scope is refused by the database');
    }
} finally {
    $dropAll();
}

echo 'Consumer installation-boundary and public-contract workflow completed.' . PHP_EOL;
