<?php

declare(strict_types=1);

// Consumer Verification Harness: installation boundary, public contract, schema and the core workflow (P0-P3).
//
// Runs in a clean consumer project that installed maatify/php-verification as a
// Composer dependency (scripts/verify-consumer.sh). Only the Composer
// autoloader is used; nothing is required from the package's src/, autoload-dev
// or test bootstrap. It proves the installation boundary, the real database
// boundary, and that the public contract (interfaces, value objects, policy,
// exceptions) loads through the production autoloader and can be consumed and
// implemented from outside the package, and (P3) that a realistic workflow runs through the public
// API against the real database: issue, refuse by cooldown, verify wrongly, verify correctly, inspect,
// release, with the observable results checked. Only the core engine's operations are exercised; the
// stages after P3 (invalidate, erase, purge, reservation consumption) add their own workflow.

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

use Maatify\SharedCommon\Infrastructure\SystemClock;
use Maatify\Verification\Contract\ErasableIssuanceThrottleInterface;
use Maatify\Verification\Engine\CoreVerificationService;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Result\CooldownActive;
use Maatify\Verification\Result\Issued;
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

    // ---- The core workflow through the public API (P3) ---------------------------------------------
    $pdo->exec('DELETE FROM `maa_verification_issuance_ledger`');
    $pdo->exec('DELETE FROM `maa_verification_scopes`');

    $logger = new class extends Psr\Log\AbstractLogger {
        /** @var list<string> */
        public array $lines = [];

        /** @param array<mixed> $context */
        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->lines[] = (is_scalar($level) ? (string) $level : 'unknown') . ': ' . $message;
        }
    };
    $service = new CoreVerificationService($pdo, $registry, $keys, new SystemClock(new DateTimeZone('Africa/Cairo')), null, $logger);

    $first = $service->issue($actor, $purpose);
    // The clock is not UTC: instants are stored as UTC and compared as instants, so the zone must not matter.
    check($first instanceof Issued && preg_match('/\A\d{6}\z/', $first->code->reveal()) === 1, 'issue returns a six-digit code to the caller');

    $again = $service->issue($actor, $purpose);
    check($again instanceof CooldownActive && $again->retryAfterSeconds >= 1 && $again->retryAfterSeconds <= 60, 'a second issue inside the cooldown is a result, not an error');

    $view = $service->inspect($actor, $purpose);
    check(count($view->liveFlows) === 1 && $view->liveFlows[0]->flowAttemptsRemaining === 5 && $view->nextStartAllowedAt !== null, 'inspect reports one live flow, its attempts and the cooldown end');

    $rawCode = $first instanceof Issued ? $first->code->reveal() : '';
    $wrong = $rawCode === '000000' ? '000001' : '000000';
    try {
        $service->verify($actor, $purpose, $wrong);
        check(false, 'a wrong code is refused');
    } catch (InvalidVerificationCodeException $refusal) {
        check($refusal->getHttpStatus() >= 400 && $refusal->getHttpStatus() < 500 && !str_contains($refusal->getMessage(), $wrong), 'a wrong code is a client-class refusal that does not echo the code');
    }
    $afterWrong = $service->inspect($actor, $purpose);
    check($afterWrong->liveFlows[0]->flowAttemptsRemaining === 4, 'the wrong attempt was charged to the flow');

    $success = $service->verify($actor, $purpose, $rawCode);
    check($first instanceof Issued && $success->flowId->equals($first->code->flowId) && !$success->isReserved(), 'the correct code verifies and consumes the flow');
    check($service->inspect($actor, $purpose)->liveFlows === [], 'after the success no flow is live');

    try {
        $service->verify($actor, $purpose, $rawCode);
        check(false, 'a used code is refused');
    } catch (InvalidVerificationCodeException) {
        check(true, 'a used code is refused');
    }

    $rows = $pdo->query('SELECT `state` FROM `maa_verification_issuance_ledger` ORDER BY `id`');
    check($rows !== false && $rows->fetchAll(PDO::FETCH_COLUMN) === ['consumed'], 'the database holds exactly one consumed flow');
    $stored = $pdo->query('SELECT `fingerprint` FROM `maa_verification_codes`');
    $fingerprint = $stored === false ? '' : (string) $stored->fetchColumn();
    check(strlen($fingerprint) === 32 && !str_contains($fingerprint, $rawCode), 'only a 32-byte fingerprint is stored, never the raw code');
    check($logger->lines === [], 'no warning was logged on the normal path');
} finally {
    $dropAll();
}

// The optional Redis layer is dormant (design 3.2): this consumer installed production dependencies only, so no
// Redis client library is present, and every class of the layer must still load, be consumable from outside, and
// refuse to be built without its client object.
if (getenv('VERIFICATION_CONSUMER_NO_REDIS_CLIENTS') === '1') {
    if (extension_loaded('redis') || class_exists(\Redis::class, false)) {
        refuse('ext-redis is still loaded; the harness must run without it (remove it from the PHP ini of this step)');
    }
    echo 'ok   ext-redis is not loaded in this consumer' . PHP_EOL;
}
check(!class_exists(\Predis\Client::class), 'no Predis in a production install: the layer is optional');
foreach ([
    \Maatify\Verification\Redis\ScriptClientInterface::class,
    \Maatify\Verification\Redis\RedisReadCache::class,
    \Maatify\Verification\Redis\RedisIssuanceThrottle::class,
    \Maatify\Verification\Redis\Client\PhpRedisScriptClient::class,
    \Maatify\Verification\Redis\Client\PredisScriptClient::class,
    \Maatify\Verification\Testing\IssuanceThrottleConformance::class,
] as $redisLayerClass) {
    check(class_exists($redisLayerClass) || interface_exists($redisLayerClass), 'the Redis layer loads without a client library: ' . $redisLayerClass);
}
foreach ([\Maatify\Verification\Redis\Client\PhpRedisScriptClient::class, \Maatify\Verification\Redis\Client\PredisScriptClient::class] as $bridge) {
    try {
        (new \ReflectionClass($bridge))->newInstance(new \stdClass());
        check(false, 'a bridge needs its client object: ' . $bridge);
    } catch (\TypeError) {
        check(true, 'a bridge needs its client object: ' . $bridge);
    }
}
$replies = new class implements \Maatify\Verification\Redis\ScriptClientInterface {
    public function eval(string $script, array $keys, array $arguments): int
    {
        return 0;
    }
};
$redisPolicies = new \Maatify\Verification\Policy\VerificationPolicyRegistry([new \Maatify\Verification\Policy\VerificationPolicy(
    actorType: new \Maatify\Verification\Value\ActorType('customer'),
    purpose: new \Maatify\Verification\Value\VerificationPurpose('email_verification'),
    codeKind: \Maatify\Verification\Enum\CodeKind::Otp,
    codeLength: 6,
    ttlSeconds: 600,
    maxAttempts: 3,
    verificationFailureBudget: 5,
    failureBudgetWindowSeconds: 3600,
    resendCooldownSchedule: [60],
    resendCooldownWindowSeconds: 3600,
)]);
$redisThrottle = new \Maatify\Verification\Redis\RedisIssuanceThrottle($replies, $redisPolicies, 'app:v1:', ['complete' => true, 'retired' => []]);
$redisThrottle->assertAllowed(new \Maatify\Verification\Value\ActorType('customer'), '42', new \Maatify\Verification\Value\VerificationPurpose('email_verification'));
check(true, 'the shipped adapters are built and used from outside with a consumer-written client');
try {
    new \Maatify\Verification\Redis\RedisReadCache($replies, $redisPolicies, 'app:v1:', []);
    check(false, 'the history declaration is mandatory');
} catch (\LogicException) {
    check(true, 'the history declaration is mandatory');
}

echo 'Consumer installation-boundary and public-contract workflow completed.' . PHP_EOL;
