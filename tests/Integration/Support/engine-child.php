<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Child process of the engine's concurrency tests: runs ONE engine operation on its own database connection and
// prints a JSON verdict. When the job names a `gate` directory the child connects, signals `ready-<pid>` there and
// waits for the file `go`; the parent writes `go` only after every child has signalled, so the operations start
// together by handshake, never by a guessed delay.
//
//   php engine-child.php '<json>'   with { op, clock, actor, gate?, pause?, purpose?, code?, flow?, fingerprint? }

use Maatify\Verification\Service\CoreVerificationService;
use Maatify\Verification\Factory\VerificationFactory;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\Tests\Support\MutableClock;
use Maatify\Verification\Tests\Support\Policies;
use Maatify\Verification\Tests\Support\StaticKeys;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$decoded = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (!is_array($decoded)) {
    throw new \InvalidArgumentException('The job must be a JSON object.');
}

/**
 * A job field as text; the parent builds every field, so anything else is a bug in the test.
 *
 * @param array<mixed> $job
 */
function field(array $job, string $key): string
{
    $value = $job[$key] ?? null;

    return is_string($value) || is_int($value) || is_float($value) ? (string) $value : throw new \InvalidArgumentException('Job field ' . $key . ' is missing.');
}

$payload = $decoded;

$pdo = IntegrationDatabase::connect();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');

$service = VerificationFactory::fromPdo(
    $pdo,
    new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
    isset($payload['pause']) ? new PausingKeys(StaticKeys::single(), field($payload, 'pause')) : StaticKeys::single(),
    MutableClock::at(field($payload, 'clock')),
);

$actor = new ActorKey(new ActorType('customer'), field($payload, 'actor'));
$purpose = new VerificationPurpose(isset($payload['purpose']) ? field($payload, 'purpose') : 'email_verification');

if (isset($payload['gate'])) {
    $gate = field($payload, 'gate');
    touch($gate . '/ready-' . getmypid());
    $deadline = microtime(true) + 30;

    while (!is_file($gate . '/go')) {
        if (microtime(true) > $deadline) {
            throw new \RuntimeException('The race was never released.');
        }

        usleep(200);
    }
}

try {
    $result = match ($payload['op']) {
        'verify' => [
            'result' => 'verified',
            'flow' => $service->verify(
                $actor,
                $purpose,
                field($payload, 'code'),
                isset($payload['flow']) ? new FlowId((int) field($payload, 'flow')) : null,
            )->flowId->value,
        ],
        'reserve' => (static function () use ($service, $actor, $purpose, $payload): array {
            $reservation = $service->verify($actor, $purpose, field($payload, 'code'), null, ConsumeModeEnum::TransactionalConsume)->reservation;

            return $reservation === null
                ? ['result' => 'not_reserved']
                : ['result' => 'reserved', 'flow' => $reservation->flowId->value, 'token' => $reservation->token(), 'until' => $reservation->consumeUntil->format('Y-m-d H:i:s.u')];
        })(),
        'finalize' => (static function () use ($service, $pdo, $payload): array {
            $reservation = new ConsumeReservation(new FlowId((int) field($payload, 'flow')), field($payload, 'token'), new \DateTimeImmutable(field($payload, 'until') . ' UTC'));
            $pdo->beginTransaction();

            try {
                $service->finalizeConsumption($reservation);
                $pdo->commit();
            } catch (\Throwable $exception) {
                $pdo->rollBack();

                throw $exception;
            }

            return ['result' => 'finalized'];
        })(),
        'release_consume' => (static function () use ($service, $payload): array {
            $reservation = new ConsumeReservation(new FlowId((int) field($payload, 'flow')), field($payload, 'token'), new \DateTimeImmutable(field($payload, 'until') . ' UTC'));

            return ['result' => $service->releaseConsumption($reservation) ? 'restored' : 'not_restored'];
        })(),
        'issue' => (static function () use ($service, $actor, $purpose): array {
            $outcome = $service->issue($actor, $purpose, IssueModeEnum::ReplaceActive);

            return match (true) {
                $outcome instanceof IssuedDTO => ['result' => 'issued', 'flow' => $outcome->code->flowId->value, 'code' => $outcome->code->reveal()],
                $outcome instanceof CooldownActiveDTO => ['result' => 'cooldown'],
                $outcome instanceof AlreadyActiveDTO => ['result' => 'already_active'],
                default => ['result' => 'unknown'],
            };
        })(),
        'start' => (static function () use ($service, $actor, $purpose): array {
            $outcome = $service->startFlow($actor, $purpose, IssueModeEnum::ReplaceActive);

            return match (true) {
                $outcome instanceof StartedDTO => ['result' => 'started', 'flow' => $outcome->flowId->value],
                $outcome instanceof CooldownActiveDTO => ['result' => 'cooldown'],
                default => ['result' => 'other'],
            };
        })(),
        // Replaces the scope's flow `times` times, moving this process's clock past the cooldown before each start.
        'replace_loop' => (static function () use ($pdo, $actor, $purpose, $payload): array {
            $clock = MutableClock::at(field($payload, 'clock'));
            $replacer = VerificationFactory::fromPdo(
                $pdo,
                new VerificationPolicyRegistry([Policies::email(limits: [3600 => 1000])]),
                StaticKeys::single(),
                $clock,
            );
            $count = 0;

            for ($i = 0; $i < (int) field($payload, 'times'); ++$i) {
                $clock->advance('+301 seconds');
                $count += $replacer->startFlow($actor, $purpose) instanceof StartedDTO ? 1 : 0;
            }

            return ['result' => 'replaced', 'count' => $count];
        })(),
        'materialize' => (static function () use ($service, $payload): array {
            $issued = $service->materialize(new FlowId((int) field($payload, 'flow')));

            return ['result' => 'materialized', 'flow' => $issued->flowId->value, 'code' => $issued->reveal()];
        })(),
        'prepare_without_code' => (static function () use ($service, $payload): array {
            $service->prepareWithoutCode(new FlowId((int) field($payload, 'flow')));

            return ['result' => 'prepared', 'flow' => (int) field($payload, 'flow')];
        })(),
        'release' => [
            'result' => $service->releaseIssuance(new IssuedCode(
                new FlowId((int) field($payload, 'flow')),
                field($payload, 'code'),
                CodeKindEnum::Otp,
                new \DateTimeImmutable('2030-01-01', new \DateTimeZone('UTC')),
                (string) hex2bin(field($payload, 'fingerprint')),
            )) ? 'released' : 'not_released',
        ],
        'invalidate' => ['result' => 'invalidated', 'count' => $service->invalidateAllFor($actor, isset($payload['all']) ? null : $purpose)->flowsInvalidated],
        'invalidate_own' => (static function () use ($service, $pdo, $actor): array {
            // With the setting on (the default since 11.6.2) the server answers what another session committed with a conflict.
            $pdo->exec('SET SESSION innodb_snapshot_isolation = OFF');
            $pdo->beginTransaction();

            try {
                $count = $service->invalidateAllFor($actor, ownership: TransactionOwnershipEnum::Consumer)->flowsInvalidated;
                $pdo->commit();
            } catch (\Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $exception;
            }

            return ['result' => 'invalidated', 'count' => $count];
        })(),
        'erase' => (static function () use ($service, $actor): array {
            $report = $service->eraseActor($actor);

            return ['result' => $report->isComplete() ? 'erased' : 'incomplete'];
        })(),
        'purge' => (static function () use ($pdo, $payload): array {
            $report = (VerificationFactory::purgeFromPdo(
                $pdo,
                new VerificationPolicyRegistry([Policies::email(), Policies::reset()]),
                MutableClock::at(field($payload, 'clock')),
            ))->run((int) field($payload, 'retention'));

            return ['result' => 'purged', 'flows' => $report->flowsDeleted, 'scopes' => $report->scopesDeleted];
        })(),
        default => ['result' => 'bad_op'],
    };
} catch (\Throwable $exception) {
    $result = ['result' => 'error', 'class' => $exception::class];
}

echo json_encode($result, JSON_THROW_ON_ERROR);
