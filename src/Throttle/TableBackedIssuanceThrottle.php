<?php

declare(strict_types=1);

namespace Maatify\Verification\Throttle;

use DateTimeImmutable;
use LogicException;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Engine\Cooldown;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\VerificationExceptionInterface;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\Persistence\Column;
use Maatify\Verification\Persistence\Connection;
use Maatify\Verification\Persistence\Tables;
use Maatify\Verification\Persistence\Timestamp;
use Maatify\Verification\Policy\VerificationPolicyRegistry;
use Maatify\Verification\Value\ActorType;
use Maatify\Verification\Value\VerificationPurpose;
use PDO;
use PDOException;
use RuntimeException;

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
     * @throws LogicException When `$pdo` is not in exception error mode.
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
     * @throws VerificationInfrastructureException When the ledger cannot be read or returns a row of an unexpected shape.
     */
    public function assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void
    {
        try {
            $this->assertAllowedAt($actorType, $actorId, $purpose, $this->clock->now());
        } catch (VerificationExceptionInterface $refusal) {
            throw $refusal;
        } catch (PDOException|RuntimeException $failure) {
            throw new VerificationInfrastructureException('The issuance throttle cannot read the ledger.', previous: $failure);
        }
    }

    /**
     * The same check at an instant the caller already read, so one operation uses one instant throughout.
     *
     * This is the entry point the engine calls inside its own transaction. A storage failure propagates as the
     * original `PDOException` there, because the transaction runner replays a deadlock by recognising that exact
     * exception and the engine converts any other failure itself; use {@see self::assertAllowed()} outside the
     * engine.
     *
     * @throws VerificationRateLimitedException When any window of the policy is full.
     * @throws PolicyNotRegisteredException When no policy is registered for the pair.
     * @throws PDOException On a storage failure, unchanged.
     * @throws RuntimeException When the ledger returns a row of an unexpected shape.
     */
    public function assertAllowedAt(ActorType $actorType, string $actorId, VerificationPurpose $purpose, DateTimeImmutable $now): void
    {
        $policy = $this->policies->get($actorType, $purpose);
        $widest = max(0, ...array_keys($policy->issuanceLimits));

        $statement = $this->pdo->prepare(
            'SELECT l.`created_at` FROM `' . Tables::LEDGER . '` l '
            . 'JOIN `' . Tables::SCOPES . '` s ON s.`id` = l.`scope_id` '
            . 'WHERE s.`actor_type` = :actor_type AND s.`actor_id` = :actor_id AND s.`purpose` = :purpose '
            . 'AND l.`created_at` > :since ORDER BY l.`created_at` ASC, l.`id` ASC',
        );
        $statement->execute([
            'actor_type' => $actorType->value,
            'actor_id' => $actorId,
            'purpose' => $purpose->value,
            'since' => Timestamp::toStorage($now->modify('-' . $widest . ' seconds')),
        ]);

        $created = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('The ledger returned a row of an unexpected shape.');
            }

            $created[] = Column::time($row, 'created_at');
        }

        $retryAfter = 0;

        foreach ($policy->issuanceLimits as $window => $allowed) {
            $inside = array_values(array_filter(
                $created,
                static fn(DateTimeImmutable $at): bool => $at > $now->modify('-' . $window . ' seconds'),
            ));

            if (count($inside) < $allowed) {
                continue;
            }

            $mustLeave = $inside[count($inside) - $allowed];
            $retryAfter = max($retryAfter, Cooldown::secondsUntil($mustLeave->modify('+' . $window . ' seconds'), $now));
        }

        if ($retryAfter > 0) {
            throw new VerificationRateLimitedException($retryAfter);
        }
    }
}
