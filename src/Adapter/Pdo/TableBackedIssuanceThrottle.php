<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Pdo;

use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Exception\VerificationInternalException;
use DateTimeImmutable;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Service\Cooldown;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Repository\Pdo\Column;
use Maatify\Verification\Repository\Pdo\Connection;
use Maatify\Verification\Repository\Pdo\Tables;
use Maatify\Verification\Repository\Pdo\Timestamp;
use Maatify\Verification\Repository\Pdo\TransientFailure;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PDO;
use PDOException;

/**
 * The built-in issuance throttle: counts the actor's flows in the ledger, in every state, released ones included.
 *
 * For each `window => allowed` pair of the policy, `allowed` flows may be created in any `window` seconds. This
 * class only reads, so it is safe to re-run: its "consumption" is the ledger entry of the flow the engine then
 * inserts in the same transaction, which is why the engine evaluates it inside the first stage, under the scope
 * lock, on the same connection (design 3.2, D10). A refusal carries the exact wait until the oldest entry that
 * must leave the window has left it.
 *
 * It is the only throttle the engine evaluates inside the transaction; any other implementation is called once
 * before it.
 */
final readonly class TableBackedIssuanceThrottle implements IssuanceThrottleInterface
{
    /**
     * @param PDO $pdo The library's connection; in `PDO::ERRMODE_EXCEPTION`.
     *
     * @throws InvalidValueException When `$pdo` is not in exception error mode.
     */
    public function __construct(
        private PDO $pdo,
        private ClockInterface $clock,
        private VerificationPolicyRegistry $policies,
    ) {
        Connection::requireExceptionMode($pdo);
    }

    /**
     * @throws VerificationRateLimitedException When any window of the policy is full.
     * @throws PolicyNotRegisteredException When no policy is registered for the pair.
     * @throws VerificationInfrastructureException When the ledger read failed with a deadlock, or with a lock wait timeout while no transaction is open; retryable. A lock wait timeout inside an open (consumer) transaction rolls back only the statement and is not classified: it propagates as the original PDOException.
     * @throws VerificationInternalException When the ledger returns a row of an unexpected shape.
     * @throws PDOException Any other storage failure, unchanged.
     */
    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
    {
        try {
            $this->assertAllowedAt($actorType, $actorId, $purpose, $this->clock->now());
        } catch (PDOException $failure) {
            if (TransientFailure::matches($failure, $this->pdo)) {
                throw new VerificationInfrastructureException('The issuance throttle cannot read the ledger.', previous: $failure);
            }

            throw $failure;
        }
    }

    /**
     * The same check at an instant the caller already read, so one operation uses one instant throughout.
     *
     * This is the entry point the engine calls inside its own transaction. A storage failure propagates as the
     * original `PDOException` there, because the transaction runner replays a deadlock by recognising that exact
     * exception and the engine classifies the failure itself; use {@see self::assertAllowed()} outside the engine.
     *
     * @throws VerificationRateLimitedException When any window of the policy is full.
     * @throws PolicyNotRegisteredException When no policy is registered for the pair.
     * @throws PDOException On a storage failure, unchanged.
     * @throws VerificationInternalException When the ledger returns a row of an unexpected shape.
     */
    public function assertAllowedAt(ActorType $actorType, string $actorId, VerificationPurpose $purpose, DateTimeImmutable $now): void
    {
        $policy = $this->policies->get($actorType, $purpose);
        $widest = max(0, ...array_keys($policy->issuanceLimits));

        $since = Timestamp::windowStart($now, $widest);
        $statement = $this->pdo->prepare(
            'SELECT l.`created_at` FROM `' . Tables::LEDGER . '` l '
            . 'JOIN `' . Tables::SCOPES . '` s ON s.`id` = l.`scope_id` '
            . 'WHERE s.`actor_type` = :actor_type AND s.`actor_id` = :actor_id AND s.`purpose` = :purpose '
            . ($since === null ? '' : 'AND l.`created_at` > :since ')
            . 'ORDER BY l.`created_at` ASC, l.`id` ASC',
        );
        $parameters = [
            'actor_type' => $actorType->value,
            'actor_id' => $actorId,
            'purpose' => $purpose->value,
        ];

        if ($since !== null) {
            $parameters['since'] = Timestamp::toStorage($since);
        }

        $statement->execute($parameters);

        $created = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new VerificationInternalException('The ledger returned a row of an unexpected shape.');
            }

            $created[] = Column::time($row, 'created_at');
        }

        $retryAfter = 0;

        foreach ($policy->issuanceLimits as $window => $allowed) {
            $start = Timestamp::windowStart($now, $window);
            $inside = array_values(array_filter(
                $created,
                static fn(DateTimeImmutable $at): bool => $start === null || $at > $start,
            ));

            if (count($inside) < $allowed) {
                continue;
            }

            $mustLeave = $inside[count($inside) - $allowed];
            $retryAfter = max($retryAfter, Cooldown::secondsUntil(Timestamp::after($mustLeave, $window), $now));
        }

        if ($retryAfter > 0) {
            throw new VerificationRateLimitedException($retryAfter);
        }
    }
}
