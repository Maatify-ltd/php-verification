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
// API against the real database: issue, refuse by cooldown, verify wrongly, verify correctly and inspect,
// with the observable results checked, then reservation consumption (commit, rollback and release,
// a forged token), invalidation, the read cache, erasure, purge and a real two-process race on one code.

use Composer\InstalledVersions;
use Maatify\Verification\Factory\VerificationFactory;

/** The pipe opened by proc_open at an index, or null; the pipe array's type differs between analyser versions. */
function pipeAt(mixed $pipes, int $index): mixed
{
    return is_array($pipes) ? ($pipes[$index] ?? null) : null;
}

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
use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Adapter\Memory\InMemoryReadCache;
use Maatify\Verification\ValueObject\ReadToken;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\Service\PurgeExpiredCodes;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\ConsumptionNotReservedException;
use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\Exception\ActorTypeRequiredException;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\Factory\ActorKeyFactory;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use Maatify\Verification\Service\VerificationServiceInterface;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\Verification\Management\Criteria\FlowSearchCriteria;
use Maatify\Verification\Management\Criteria\ScopeSearchCriteria;
use Maatify\Verification\Management\Enum\FlowStatusEnum;

foreach ([
    VerificationServiceInterface::class,
    IssuanceThrottleInterface::class,
    ErasableIssuanceThrottleInterface::class,
    HashKeyProviderInterface::class,
    ActorKey::class,
    VerificationPolicy::class,
    IssuedCode::class,
    FlowStateEnum::class,
] as $contractType) {
    $reflection = new ReflectionClass($contractType);
    check(
        is_string($path) && str_starts_with((string) $reflection->getFileName(), realpath($path) . '/src/'),
        'contract type loads from the installed package through the production autoloader: ' . $reflection->getShortName(),
    );
}
check(count((new ReflectionClass(VerificationServiceInterface::class))->getMethods()) === 12, 'the service exposes the twelve operations');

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
    codeKind: CodeKindEnum::Otp,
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
    new VerificationPolicy($actor->type, $purpose, CodeKindEnum::Otp, 6, 600, 5, 10, 3600, [60, 120, 300], 30);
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
$issued = new IssuedCode(new FlowId(1), '123456', CodeKindEnum::Otp, new DateTimeImmutable('2030-01-01T00:00:00+00:00'), 'fp');
try {
    serialize($issued);
    check(false, 'an issued code cannot be serialized');
} catch (\Maatify\Verification\Exception\UnsupportedOperationException) {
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
    $service = VerificationFactory::fromPdo($pdo, $registry, $keys, new SystemClock(new DateTimeZone('Africa/Cairo')), null, $logger);

    $first = $service->issue($actor, $purpose);
    // The clock is not UTC: instants are stored as UTC and compared as instants, so the zone must not matter.
    check($first instanceof IssuedDTO && preg_match('/\A\d{6}\z/', $first->code->reveal()) === 1, 'issue returns a six-digit code to the caller');

    $again = $service->issue($actor, $purpose);
    check($again instanceof CooldownActiveDTO && $again->retryAfterSeconds >= 1 && $again->retryAfterSeconds <= 60, 'a second issue inside the cooldown is a result, not an error');

    $view = $service->inspect($actor, $purpose);
    check(count($view->liveFlows) === 1 && $view->liveFlows[0]->flowAttemptsRemaining === 5 && $view->nextStartAllowedAt !== null, 'inspect reports one live flow, its attempts and the cooldown end');

    $rawCode = $first instanceof IssuedDTO ? $first->code->reveal() : '';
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
    check($first instanceof IssuedDTO && $success->flowId->equals($first->code->flowId) && !$success->isReserved(), 'the correct code verifies and consumes the flow');
    check($service->inspect($actor, $purpose)->liveFlows === [], 'after the success no flow is live');
    $latest = $service->latestFlow($actor, $purpose);
    check(
        $latest !== null && $latest->flowId->equals($success->flowId) && !$latest->live && !$latest->exhausted && $latest->flowAttemptsRemaining === 4,
        'latestFlow reports the consumed flow as ended with its attempts left, not as exhausted',
    );

    $spent = new ActorKey(new ActorType('customer'), 'latest-exhausted');
    check($service->latestFlow($spent, $purpose) === null, 'latestFlow of an actor without a flow is null');
    $spentIssue = $service->issue($spent, $purpose);
    $spentWrong = $spentIssue instanceof IssuedDTO && $spentIssue->code->reveal() === '000000' ? '000001' : '000000';
    for ($i = 0; $i < 5; ++$i) {
        try {
            $service->verify($spent, $purpose, $spentWrong);
            check(false, 'a wrong code is refused');
        } catch (InvalidVerificationCodeException) {
        }
    }
    $exhausted = $service->latestFlow($spent, $purpose);
    check($exhausted !== null && !$exhausted->live && $exhausted->exhausted && $exhausted->flowAttemptsRemaining === 0, 'latestFlow reports the flow that used all of its attempts as exhausted');
    $service->eraseActor($spent);
    check($service->latestFlow($spent, $purpose) === null, 'after erasure no flow is on record');

    $silent = new ActorKey(new ActorType('customer'), 'prepared-without-code');
    $silentStart = $service->startFlow($silent, $purpose);
    check($silentStart instanceof StartedDTO, 'a flow to prepare without a code is started');
    $silentFlow = $silentStart instanceof StartedDTO ? $silentStart->flowId : throw new RuntimeException('No flow.');
    $service->prepareWithoutCode($silentFlow);
    try {
        $service->materialize($silentFlow);
        check(false, 'no code is issued after a preparation without one');
    } catch (FlowAlreadyMaterializedException) {
        check(true, 'no code is issued after a preparation without one');
    }
    try {
        $service->verify($silent, $purpose, '000000', $silentFlow);
        check(false, 'a flow prepared without a code refuses every input');
    } catch (InvalidVerificationCodeException) {
        check($service->inspect($silent, $purpose)->liveFlows[0]->flowAttemptsRemaining === 4, 'a flow prepared without a code refuses and charges like any other');
    }
    $service->eraseActor($silent);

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

    // ---- Reservation consumption, invalidation, read cache, erasure, purge and a real race (P3-P7) -----
    $reserveService = VerificationFactory::fromPdo($pdo, $registry, $keys, new SystemClock(new DateTimeZone('UTC')), logger: $logger);
    $states = static function () use ($pdo): array {
        $statement = $pdo->query('SELECT `state` FROM `maa_verification_issuance_ledger` ORDER BY `id`');

        return $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
    };
    /** @return array{string, ConsumeReservation} */
    $reserveFor = static function (ActorKey $who) use ($reserveService, $purpose): array {
        $issued = $reserveService->issue($who, $purpose);
        $raw = $issued instanceof IssuedDTO ? $issued->code->reveal() : '';
        $reserved = $reserveService->verify($who, $purpose, $raw, mode: ConsumeModeEnum::TransactionalConsume);

        return [$raw, $reserved->reservation ?? throw new LogicException('TransactionalConsume returned no reservation.')];
    };

    // TransactionalConsume: reserved, finalized inside the consumer's own transaction, committed.
    $buyer = new ActorKey(new ActorType('customer'), 'tx-commit');
    [, $reservation] = $reserveFor($buyer);
    check(strlen($reservation->token()) > 0, 'TransactionalConsume returns a reservation instead of consuming');
    check(count($reserveService->inspect($buyer, $purpose)->liveFlows) === 1, 'a reserved flow is still live until it is finalized');
    $stateOf = static function (ConsumeReservation $of) use ($pdo): ?string {
        $statement = $pdo->prepare('SELECT `state` FROM `maa_verification_issuance_ledger` WHERE `id` = ?');
        $statement->execute([$of->flowId->value]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    };
    $consumedBefore = count(array_keys($states(), 'consumed', true));
    check($stateOf($reservation) !== 'consumed', 'this flow is not consumed before it is finalized');
    $pdo->beginTransaction();
    $handle = $reserveService->finalizeConsumption($reservation);
    $pdo->commit();
    $handle->invalidate();
    check($reserveService->inspect($buyer, $purpose)->liveFlows === [], 'finalizeConsumption plus the consumer commit consumes the flow');
    check($stateOf($reservation) === 'consumed', 'the database holds this very flow as consumed');
    check(count(array_keys($states(), 'consumed', true)) === $consumedBefore + 1, 'exactly one more consumed flow exists after the commit');

    // Finalize rolled back together with the consumer's effect, then the reservation is released and the code still works.
    $rolled = new ActorKey(new ActorType('customer'), 'tx-rollback');
    [$rolledCode, $rolledReservation] = $reserveFor($rolled);
    $pdo->beginTransaction();
    $reserveService->finalizeConsumption($rolledReservation);
    $pdo->rollBack();
    check(count($reserveService->inspect($rolled, $purpose)->liveFlows) === 1, 'a finalize that rolled back did not consume the flow');
    check($reserveService->releaseConsumption($rolledReservation), 'releaseConsumption gives the reservation back after the confirmed rollback');
    check(!$reserveService->verify($rolled, $purpose, $rolledCode)->isReserved(), 'the same code verifies after the release');

    // A forged reservation is refused.
    $forger = new ActorKey(new ActorType('customer'), 'tx-forged');
    [, $genuine] = $reserveFor($forger);
    $forged = new ConsumeReservation($genuine->flowId, 'forged-token-' . str_repeat('x', 20), $genuine->consumeUntil);
    $pdo->beginTransaction();
    try {
        $reserveService->finalizeConsumption($forged);
        check(false, 'a forged reservation token is refused');
    } catch (ConsumptionNotReservedException) {
        check(true, 'a forged reservation token is refused as not reserved');
    } catch (VerificationExceptionInterface $other) {
        check(false, 'a forged reservation token is refused as not reserved, not as ' . $other::class);
    } finally {
        $pdo->rollBack();
    }

    // Invalidation.
    $invalid = new ActorKey(new ActorType('customer'), 'invalidate');
    $reserveService->issue($invalid, $purpose);
    check($reserveService->invalidateAllFor($invalid, $purpose)->flowsInvalidated === 1, 'invalidateAllFor reports the flow it ended');
    check($reserveService->inspect($invalid, $purpose)->liveFlows === [], 'an invalidated flow is no longer live');

    // A Cached read is served from the cache, equals a Fresh read of the database, and never outlives a write.
    $cache = new class (new InMemoryReadCache(new SystemClock(new DateTimeZone('UTC')))) implements VerificationReadCacheInterface {
        public int $hits = 0;
        public int $stored = 0;

        public function __construct(private readonly VerificationReadCacheInterface $inner) {}

        public function beginRead(ActorKey $actor): ReadToken
        {
            return $this->inner->beginRead($actor);
        }

        public function get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
        {
            $view = $this->inner->get($actor, $purpose);
            $this->hits += $view === null ? 0 : 1;

            return $view;
        }

        public function put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
        {
            $accepted = $this->inner->put($token, $purpose, $view, $ttlSeconds);
            $this->stored += $accepted ? 1 : 0;

            return $accepted;
        }

        public function invalidateActor(ActorKey $actor): void
        {
            $this->inner->invalidateActor($actor);
        }
    };
    $cachedService = VerificationFactory::fromPdo($pdo, $registry, $keys, new SystemClock(new DateTimeZone('UTC')), cache: $cache, logger: $logger);
    $cached = new ActorKey(new ActorType('customer'), 'cached');
    $cachedService->issue($cached, $purpose);
    $fresh = $cachedService->inspect($cached, $purpose, ReadConsistencyEnum::Fresh);
    check($cache->hits === 0 && $cache->stored === 0, 'a Fresh read neither reads nor fills the cache');
    $viewA = $cachedService->inspect($cached, $purpose, ReadConsistencyEnum::Cached);
    check($cache->hits === 0 && $cache->stored === 1, 'the first Cached read misses and stores one view');
    $viewB = $cachedService->inspect($cached, $purpose, ReadConsistencyEnum::Cached);
    check($cache->hits === 1 && $cache->stored === 1, 'the second Cached read is served from the cache');
    check(
        count($fresh->liveFlows) === 1 && count($viewA->liveFlows) === 1 && count($viewB->liveFlows) === 1
            && $viewA->liveFlows[0]->flowId->equals($fresh->liveFlows[0]->flowId)
            && $viewB->liveFlows[0]->flowId->equals($fresh->liveFlows[0]->flowId)
            && $viewA->liveFlows[0]->flowAttemptsRemaining === $fresh->liveFlows[0]->flowAttemptsRemaining
            && $viewB->liveFlows[0]->flowAttemptsRemaining === $fresh->liveFlows[0]->flowAttemptsRemaining,
        'a cached view equals the Fresh view of the database',
    );
    $cachedService->invalidateAllFor($cached, $purpose);
    check($cachedService->inspect($cached, $purpose, ReadConsistencyEnum::Cached)->liveFlows === [], 'a library write drops the cached view');
    check($cache->hits === 1, 'the read after the write was a miss, not the dropped entry');

    // A real race: two processes verify the same correct code at the same moment; exactly one wins.
    $racer = new ActorKey(new ActorType('customer'), 'race');
    $raced = $reserveService->issue($racer, $purpose);
    $raceCode = $raced instanceof IssuedDTO ? $raced->code->reveal() : '';
    $go = sys_get_temp_dir() . '/consumer-race-go-' . bin2hex(random_bytes(6));
    $here = (string) getcwd();
    $processes = [];
    $readyFiles = [];
    foreach ([1, 2] as $child) {
        $readyFiles[$child] = sys_get_temp_dir() . '/consumer-race-ready-' . $child . '-' . bin2hex(random_bytes(6));
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $here . '/verify-child.php', $readyFiles[$child], $go, 'email_verification', 'race', $raceCode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $here,
        );
        if (!is_resource($process)) {
            refuse('race child ' . $child . ' could not be started');
        }
        $stdout = pipeAt($pipes, 1);
        $stderr = pipeAt($pipes, 2);
        if (!is_resource($stdout) || !is_resource($stderr)) {
            refuse('race child ' . $child . ' has no output pipes');
        }
        check(true, 'race child ' . $child . ' started');
        $processes[$child] = [$process, $stdout, $stderr];
    }
    $deadline = microtime(true) + 30.0;
    while (microtime(true) < $deadline && count(array_filter($readyFiles, 'is_file')) < 2) {
        usleep(5000);
    }
    check(count(array_filter($readyFiles, 'is_file')) === 2, 'both race children are ready');
    file_put_contents($go, '1');
    $codes = [];
    foreach ($processes as [$process, $stdout, $stderr]) {
        $errors = stream_get_contents($stderr);
        stream_get_contents($stdout);
        $codes[] = proc_close($process);
        if ($errors !== '' && $errors !== false) {
            fwrite(STDERR, $errors);
        }
    }
    foreach ([...$readyFiles, $go] as $leftover) {
        if (is_file($leftover)) {
            unlink($leftover);
        }
    }
    sort($codes);
    check($codes === [0, 3], 'of two concurrent verifications of one code exactly one succeeds and the other is refused as invalid');

    // Management search, with the paginator of the installed maatify/php-persistence.
    $management = VerificationFactory::managementFromPdo($pdo, $registry, new SystemClock(new DateTimeZone('UTC')));
    $invalidated = $management->searchFlows(new FlowSearchCriteria(actorId: $invalid->id, statuses: [FlowStatusEnum::Invalidated]));
    check($invalidated->filtered === 1 && $invalidated->total > 1 && $invalidated->data[0]->actor->equals($invalid), 'the flow search finds the invalidated flow of one actor among all flows');
    $listed = $management->searchScopes(new ScopeSearchCriteria(new PageRequest(perPage: 1), actorId: $invalid->id));
    check($listed->filtered === 1 && $listed->data[0]->hasLiveFlow === false && $listed->data[0]->budgetExhausted === false, 'the scope search reports its guess budget and that no flow is live');

    // Erasure.
    $erase = new ActorKey(new ActorType('customer'), 'erase');
    $reserveService->issue($erase, $purpose);
    $erased = $reserveService->eraseActor($erase);
    check($erased->isComplete(), 'eraseActor reports a complete erasure');
    $left = $pdo->query("SELECT COUNT(*) FROM `maa_verification_scopes` WHERE `actor_id` = 'erase'");
    check($left !== false && (int) $left->fetchColumn() === 0, 'an erased actor leaves no scope row');

    // Purge, with a clock thirty days ahead so that everything ended above is past its retention.
    $future = new class implements ClockInterface {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('+30 days', new DateTimeZone('UTC'));
        }

        public function getTimezone(): DateTimeZone
        {
            return new DateTimeZone('UTC');
        }
    };
    $purge = VerificationFactory::purgeFromPdo($pdo, $registry, $future, $logger);
    $report = $purge->run($purge->minimumRetentionSeconds());
    check($report->flowsDeleted >= 4 && $report->codesDeleted >= 4, 'purge deletes the ended flows and their stored codes');
    $remaining = $pdo->query('SELECT COUNT(*) FROM `maa_verification_issuance_ledger`');
    check($remaining !== false && (int) $remaining->fetchColumn() === 0, 'after the purge no ended flow is left in the ledger');
    check($logger->lines === [], 'no warning was logged by any of the operations above');
} finally {
    $dropAll();
}

// The optional Redis layer is dormant (design 3.2): this consumer installed production dependencies only, so no
// Redis client library is present, and every class of the layer must still load, be consumable from outside, and
// report the missing capability (not a language TypeError) when built without its client library.
if (getenv('VERIFICATION_CONSUMER_NO_REDIS_CLIENTS') === '1') {
    if (extension_loaded('redis') || class_exists(\Redis::class, false)) {
        refuse('ext-redis is still loaded; the harness must run without it (remove it from the PHP ini of this step)');
    }
    echo 'ok   ext-redis is not loaded in this consumer' . PHP_EOL;
}
check(!class_exists(\Predis\Client::class), 'no Predis in a production install: the layer is optional');
foreach ([
    \Maatify\Verification\Adapter\Redis\ScriptClientInterface::class,
    \Maatify\Verification\Adapter\Redis\RedisReadCache::class,
    \Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle::class,
    \Maatify\Verification\Adapter\Redis\Client\PhpRedisScriptClient::class,
    \Maatify\Verification\Adapter\Redis\Client\PredisScriptClient::class,
    \Maatify\Verification\Contract\Conformance\IssuanceThrottleConformance::class,
] as $redisLayerClass) {
    check(class_exists($redisLayerClass) || interface_exists($redisLayerClass), 'the Redis layer loads without a client library: ' . $redisLayerClass);
}
foreach ([\Maatify\Verification\Adapter\Redis\Client\PhpRedisScriptClient::class, \Maatify\Verification\Adapter\Redis\Client\PredisScriptClient::class] as $bridge) {
    try {
        (new \ReflectionClass($bridge))->newInstance(new \stdClass());
        check(false, 'a bridge without its client library reports the missing capability: ' . $bridge);
    } catch (\Maatify\Verification\Exception\CapabilityUnavailableException) {
        check(true, 'a bridge without its client library reports the missing capability: ' . $bridge);
    }
}
$replies = new class implements \Maatify\Verification\Adapter\Redis\ScriptClientInterface {
    public function eval(string $script, array $keys, array $arguments): int
    {
        return 0;
    }
};
$redisPolicies = new \Maatify\Verification\Config\VerificationPolicyRegistry([new \Maatify\Verification\Config\VerificationPolicy(
    actorType: new \Maatify\Verification\ValueObject\ActorType('customer'),
    purpose: new \Maatify\Verification\ValueObject\VerificationPurpose('email_verification'),
    codeKind: \Maatify\Verification\Enum\CodeKindEnum::Otp,
    codeLength: 6,
    ttlSeconds: 600,
    maxAttempts: 3,
    verificationFailureBudget: 5,
    failureBudgetWindowSeconds: 3600,
    resendCooldownSchedule: [60],
    resendCooldownWindowSeconds: 3600,
)]);
$redisThrottle = new \Maatify\Verification\Adapter\Redis\RedisIssuanceThrottle($replies, $redisPolicies, 'app:v1:', ['complete' => true, 'retired' => []]);
$redisThrottle->assertAllowed(new \Maatify\Verification\ValueObject\ActorType('customer'), '42', new \Maatify\Verification\ValueObject\VerificationPurpose('email_verification'));
check(true, 'the shipped adapters are built and used from outside with a consumer-written client');
try {
    new \Maatify\Verification\Adapter\Redis\RedisReadCache($replies, $redisPolicies, 'app:v1:', []);
    check(false, 'the history declaration is mandatory');
} catch (\Maatify\Verification\Exception\InvalidValueException) {
    check(true, 'the history declaration is mandatory');
}

echo 'Consumer installation-boundary and public-contract workflow completed.' . PHP_EOL;
