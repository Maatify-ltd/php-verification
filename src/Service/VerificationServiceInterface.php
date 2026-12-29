<?php

declare(strict_types=1);

namespace Maatify\Verification\Service;

use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\ReadConsistencyEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use Maatify\Verification\Contract\CacheInvalidationHandleInterface;
use Maatify\Verification\Exception\ActiveTransactionException;
use Maatify\Verification\Exception\ConsumptionNotReservedException;
use Maatify\Verification\Exception\FlowAlreadyMaterializedException;
use Maatify\Verification\Exception\FlowExhaustedException;
use Maatify\Verification\Exception\FlowIdRequiredException;
use Maatify\Verification\Exception\FlowInvalidatedException;
use Maatify\Verification\Exception\InvalidVerificationCodeException;
use Maatify\Verification\Exception\NoActiveTransactionException;
use Maatify\Verification\Exception\PolicyNotRegisteredException;
use Maatify\Verification\Exception\ReleaseNotAllowedException;
use Maatify\Verification\Exception\ReservationExpiredException;
use Maatify\Verification\Exception\ReservationSupersededException;
use Maatify\Verification\Exception\VerificationAttemptsExhaustedException;
use Maatify\Verification\Exception\VerificationBudgetExhaustedException;
use Maatify\Verification\Exception\VerificationCodeExpiredException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\VerificationKeyUnavailableException;
use Maatify\Verification\Exception\VerificationRateLimitedException;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\DTO\ErasureReportDTO;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\InvalidationReportDTO;
use Maatify\Verification\DTO\LatestFlowDTO;
use Maatify\Verification\ValueObject\IssuedCode;
use Maatify\Verification\DTO\IssueOutcomeInterface;
use Maatify\Verification\DTO\StartOutcomeInterface;
use Maatify\Verification\DTO\VerificationSuccessDTO;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use SensitiveParameter;

/**
 * The public operations of the verification library.
 *
 * A verification flow is the unit the library manages for one scope `(actor type, actor id, purpose)`: it starts
 * `open`, becomes `active` when a code is issued for it, and ends in one terminal state (see
 * {@see \Maatify\Verification\Enum\FlowStateEnum}). The code is only a means of proving the flow. At most one flow is
 * live per scope in this contract version.
 *
 * Contract status: this interface fixes the shape and the documented semantics of the twelve operations.
 * {@see CoreVerificationService} implements them; the status and the guarantees per operation are in
 * `VERIFICATION_PACKAGE_REFERENCE.md`.
 *
 * Transactions: `issue`, `materialize`, `prepareWithoutCode` and `verify` always run in a transaction the library owns
 * and refuse an already open one. `startFlow`, `releaseIssuance` and `invalidateAllFor` accept either ownership. The
 * library never begins, commits or replays inside a consumer-owned transaction. `finalizeConsumption` runs only inside
 * the consumer's transaction, and `releaseConsumption`, `eraseActor` and the periodic purge only in the library's.
 *
 * Failure model: expected refusals of starting a flow are results ({@see StartOutcomeInterface},
 * {@see IssueOutcomeInterface}); a refused verification, and a misuse the library detects, is an exception from the
 * {@see \Maatify\Verification\Exception\VerificationExceptionInterface} family. Not every failure joins that family,
 * only the failures the library classifies. A storage failure after which nothing is left half-done throws a retryable
 * {@see VerificationInfrastructureException} that keeps the original as its cause: a deadlock or a snapshot conflict,
 * for which the server rolls the whole transaction back, or a lock wait timeout in a library-owned transaction, which
 * the library rolled back. A failure the library cannot classify is not converted: a storage error of another kind (a
 * lost connection whose commit outcome is unknown, a missing table) reaches the caller as the original `PDOException`,
 * and a programming error as the original `Error`. An exception that a shared dependency owns (for example the
 * transaction runner's) is not wrapped either.
 *
 * Secrets: the raw code is carried only by the {@see IssuedCode} that `materialize` returns and that `issue` returns
 * inside its `IssuedDTO`, where `reveal()` reads it as often as it is called. No other result carries it, and no
 * exception of the library carries a raw code, a key or derived key material.
 */
interface VerificationServiceInterface
{
    /**
     * Starts a flow for the scope: the short first stage of issuing, which creates the flow `open` without a code.
     *
     * It checks the resend cooldown and, for the built-in throttle, the issuance limits, then applies `$mode`.
     * With `ReplaceActive` it supersedes the oldest live flow that is not `consuming`; a flow being consumed is
     * never superseded, and if the live-flow limit is filled by flows being consumed no flow is created and the
     * result is `AlreadyActiveDTO`. With `OnlyIfNoActive` any live flow, including one being consumed, yields
     * `AlreadyActiveDTO`. An expired consumption reservation is ended before the check so it cannot block starting.
     *
     * The flow expires `ttlSeconds` after it starts. A replacement throttle is called once before the transaction
     * and its consumed attempt is not refunded, even if the cooldown then refuses.
     *
     * @param ActorKey $actor The actor whose scope (actor type, actor id, purpose) the operation works on.
     * @param VerificationPurpose $purpose The purpose that, with the actor, identifies the scope.
     * @param IssueModeEnum $mode What to do when a live flow exists.
     * @param TransactionOwnershipEnum $ownership `Library` (default) or `Consumer`; with `Consumer` the flow and its
     *                                        ledger entry commit or roll back with the consumer's transaction.
     *
     * @return StartOutcomeInterface `StartedDTO`, `CooldownActiveDTO` or `AlreadyActiveDTO`.
     *
     * @throws PolicyNotRegisteredException When no policy exists for the pair.
     * @throws VerificationRateLimitedException When the throttle refuses.
     * @throws ActiveTransactionException With `Library` ownership inside an open transaction.
     * @throws NoActiveTransactionException With `Consumer` ownership without an open transaction.
     */
    public function startFlow(
        ActorKey $actor,
        VerificationPurpose $purpose,
        IssueModeEnum $mode = IssueModeEnum::ReplaceActive,
        TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library,
    ): StartOutcomeInterface;

    /**
     * Issues the code of an `open` flow: the second stage of issuing, in a library-owned transaction.
     *
     * Under the scope lock it checks that the flow is still `open` (not superseded, invalidated, expired or
     * exhausted), moves it to `active`, stores only the code's fingerprint and returns the raw code to this
     * caller alone. A late worker therefore never issues for a flow a newer flow replaced. Running it again for
     * the same flow never produces a second secret, and a flow prepared by {@see self::prepareWithoutCode()} never
     * gets a code.
     *
     * If the outcome of the commit is unknown, the issuance is treated as having happened, the raw code is not
     * returned and the storage error reaches the caller as it is; the consumer starts a new flow.
     *
     * @param FlowId $flowId The flow returned by `startFlow`.
     *
     * @throws ReservationSupersededException When a newer flow replaced it.
     * @throws ReservationExpiredException When it expired, no longer exists, or was released before a code was issued.
     * @throws FlowInvalidatedException When the consumer invalidated it.
     * @throws FlowExhaustedException When it used all of its attempts.
     * @throws FlowAlreadyMaterializedException When it was already prepared, with a code or without one, and has not
     *     ended in one of the states above.
     * @throws PolicyNotRegisteredException When no policy is registered for the flow's actor type and purpose.
     * @throws VerificationKeyUnavailableException When no fingerprint key is available.
     * @throws ActiveTransactionException Inside an open transaction.
     */
    public function materialize(FlowId $flowId): IssuedCode;

    /**
     * Prepares an `open` flow without issuing a code: the other second stage, in a library-owned transaction.
     *
     * It is for a consumer that must do comparable library work for a flow it will not send a code for. The caller
     * chooses the command; the library is not told why and stores no reason. The flow stays `open` until it ends
     * like any other, is reported by `inspect` and `latestFlow` like any other, and never accepts a code: `verify`
     * refuses every input with the ordinary refusals and charges, whatever the comparison says, and no code can be
     * issued for it afterwards.
     *
     * It does the work of `materialize` (the same lock, checks, key requests, number of statements and refusals), and
     * a flow is prepared at most once, by either command. While the prepared flow is live, and after its code was
     * used or its issuance released, both commands refuse it with {@see FlowAlreadyMaterializedException}, without
     * saying which one prepared it. Once it was replaced, invalidated, exhausted, recorded as expired or deleted,
     * the exception of that state comes instead. An earlier code is never returned again.
     *
     * This is comparable work, not a promise about the response time of a request; everything the consumer does
     * around the call, delivery included, stays the consumer's to keep neutral.
     *
     * If the outcome of the commit is unknown the storage error reaches the caller as it is; a repeated call then
     * prepares the flow if that is still possible, or is refused by the same rules.
     *
     * @param FlowId $flowId The flow returned by `startFlow`.
     *
     * @throws ReservationSupersededException When a newer flow replaced it.
     * @throws ReservationExpiredException When it expired, no longer exists, or was released before it was prepared.
     * @throws FlowInvalidatedException When the consumer invalidated it.
     * @throws FlowExhaustedException When it used all of its attempts.
     * @throws FlowAlreadyMaterializedException When it was already prepared, with a code or without one, and has not
     *     ended in one of the states above.
     * @throws PolicyNotRegisteredException When no policy is registered for the flow's actor type and purpose.
     * @throws VerificationKeyUnavailableException When no fingerprint key is available.
     * @throws ActiveTransactionException Inside an open transaction.
     */
    public function prepareWithoutCode(FlowId $flowId): void;

    /**
     * Starts a flow and issues its code in one call: `startFlow` followed by `materialize`, two library-owned
     * transactions, outside any transaction of the consumer. The start commits first and on its own, so a failure
     * of the second stage never undoes it. Inside the cooldown window the started flow counts toward the floor in
     * any state, and toward the ladder unless it ended `released` within the policy's allowance: the oldest
     * `maxReleasesPerWindow` released flows of the window are not ladder steps, and any further one is.
     *
     * If the second stage fails, what reached the database decides. When it failed before its commit (a retryable
     * `VerificationInfrastructureException` or any other failure) no code was stored and the flow is still `open`; the
     * library then tries, on a best-effort basis, to end it `released`, and if that fails too it stays `open` until it
     * expires. When the commit itself failed (normally the original `PDOException` reaches the caller) the library
     * releases nothing, because that failure is no evidence that the connection can be used again. The commit may have
     * gone through: the flow is then `active` with its code row, an undelivered issuance. If it did not, the flow is
     * `open` without a code until it expires or a new start replaces it. Not being `released`, either one counts toward
     * both the ladder and the floor. A failure therefore does not prove that no code was issued, and a new `issue` is
     * decided like any other (the cooldown, the throttle, the live flow and the mode); nothing is reissued
     * automatically.
     *
     * @param ActorKey $actor The actor whose scope (actor type, actor id, purpose) the operation works on.
     * @param VerificationPurpose $purpose The purpose that, with the actor, identifies the scope.
     * @param IssueModeEnum $mode What to do when a live flow exists.
     *
     * @return IssueOutcomeInterface `IssuedDTO`, `CooldownActiveDTO` or `AlreadyActiveDTO`.
     *
     * @throws PolicyNotRegisteredException When no policy exists for the pair.
     * @throws VerificationRateLimitedException When the throttle refuses.
     * @throws VerificationKeyUnavailableException When no fingerprint key is available.
     * @throws ActiveTransactionException Inside an open transaction.
     */
    public function issue(
        ActorKey $actor,
        VerificationPurpose $purpose,
        IssueModeEnum $mode = IssueModeEnum::ReplaceActive,
    ): IssueOutcomeInterface;

    /**
     * Verifies a code. One operation, one library-owned transaction, under the scope lock, for every flow.
     *
     * The submitted code is compared in constant time to the stored fingerprint. Every genuine failure (wrong
     * code, no live flow, expired flow, flow that never had a code, attempts reached) is charged to the shared
     * guess budget before the exception is thrown, so a thrown failure never cancels its own count; the missing-code
     * case performs a dummy comparison so it is charged and timed like a wrong code. Only a wrong code for a live
     * (`open` or `active`) flow also costs that flow an attempt, prepared without a code or not; the other refusals
     * cost the budget only. When the budget is already exhausted the call is refused before any comparison and charges
     * nothing more. A flow being consumed by another consumer is refused without waiting, charged to the budget like a
     * wrong code, and yields the neutral `InvalidVerificationCodeException`.
     * Storage and configuration failures roll back and charge nothing.
     *
     * With `ImmediateConsume` (default) a correct code is consumed in the same transaction and the budget is
     * reset. Under an eligibility-neutral policy that success ends the code and not the flow: it is charged
     * once to the flow and once to the budget, as any attempt is, without resetting the budget or restarting its
     * window, and it may take the last unit of either. The flow stays live, goes on counting attempts and ends by
     * its limit, its expiry, a replacement or an invalidation, like a flow prepared without a code. The used code is
     * refused from then on like a wrong one, and no code can be issued for the flow again. `live` therefore says that
     * a flow still counts attempts, never that a code would be accepted. With `TransactionalConsume`, under any
     * policy, it only reserves the flow (`consuming`) and returns a reservation that
     * the consumer must finalize inside its own transaction or release after a confirmed rollback. Failed
     * attempts and the budget are never rolled back with the consumer in either mode.
     *
     * @param ActorKey $actor The actor whose scope (actor type, actor id, purpose) the operation works on.
     * @param VerificationPurpose $purpose The purpose that, with the actor, identifies the scope.
     * @param string $code The submitted code; kept out of stack traces.
     * @param FlowId|null $flowId A specific flow to verify, or `null` for the scope's only live flow. A flow that
     *                            is terminal, or reserved for consumption, is refused and the refusal is charged
     *                            like a wrong code.
     * @param ConsumeModeEnum $mode `ImmediateConsume` (default) or `TransactionalConsume`.
     *
     * @throws InvalidVerificationCodeException For a wrong code and for every neutral refusal.
     * @throws VerificationCodeExpiredException When the flow expired.
     * @throws VerificationAttemptsExhaustedException When the flow reached its attempt limit.
     * @throws VerificationBudgetExhaustedException When the shared budget is exhausted; nothing is compared.
     * @throws FlowIdRequiredException Reserved for more than one live flow; never thrown in this contract version.
     * @throws PolicyNotRegisteredException When no policy exists for the pair.
     * @throws VerificationKeyUnavailableException When a required key is missing; nothing is charged.
     * @throws ActiveTransactionException Inside an open transaction.
     */
    public function verify(
        ActorKey $actor,
        VerificationPurpose $purpose,
        #[SensitiveParameter]
        string $code,
        ?FlowId $flowId = null,
        ConsumeModeEnum $mode = ConsumeModeEnum::ImmediateConsume,
    ): VerificationSuccessDTO;

    /**
     * Makes a reserved consumption final, inside the consumer's transaction (`TransactionalConsume` only).
     *
     * It touches only the flow's row, never the scope lock: `consuming` becomes `consumed`, the slot is freed and
     * the end time is stamped, subject to the flow state, the reservation token, the reservation not having
     * expired and the flow not having expired. The result is final only if the consumer's transaction commits; if
     * it rolls back the flow stays `consuming`. The library has no way to learn the commit outcome; the flow's row
     * state is the only truth.
     *
     * @param ConsumeReservation $reservation The reservation returned by `verify`; kept out of stack traces.
     *
     * @return CacheInvalidationHandleInterface A handle the consumer may call after its own commit to drop cached views.
     *
     * @throws ConsumptionNotReservedException When nothing changed, because the flow is no longer reserved under this
     *                                         reservation (already finalized or released, invalidated, erased, or the
     *                                         reservation or the flow is past its end); the consumer must roll back its
     *                                         own effect.
     * @throws NoActiveTransactionException Without an open transaction.
     */
    public function finalizeConsumption(
        #[SensitiveParameter]
        ConsumeReservation $reservation,
    ): CacheInvalidationHandleInterface;

    /**
     * Returns a reserved flow to `active` after the consumer's rollback is confirmed, in a library-owned
     * transaction.
     *
     * The flow keeps its slot. The database, not the consumer's claim, decides: it succeeds only if the flow is
     * still `consuming` under this reservation, before `consumeUntil` and before the flow's own expiry. A flow that
     * was consumed, or whose outcome cannot be established, is never restored; while a transaction that finalized it
     * is still open the call does not wait and restores nothing. The restoration is justified only when the
     * consumption and the consumer's functional effect were in the same database transaction; an exception reaching
     * the consumer does not by itself prove the rollback, and the library cannot verify that the effect shared the
     * transaction.
     *
     * @param ConsumeReservation $reservation The reservation returned by `verify`; kept out of stack traces.
     *
     * @return bool `true` when the flow is `active` again; `false` when it was not restored.
     *
     * @throws ActiveTransactionException Inside an open transaction.
     */
    public function releaseConsumption(
        #[SensitiveParameter]
        ConsumeReservation $reservation,
    ): bool;

    /**
     * Reads the current flow state of the scope without deciding anything.
     *
     * The view is eligibility-neutral: it never reveals whether a code exists or was issued. `Fresh` (default)
     * reads the database; `Cached` is for display only and may lag by the cache TTL. Expiry is judged on the
     * clock at read time, never taken from the cache. Inside an open transaction on the library's connection a
     * `Cached` read is the `Fresh` read and stores nothing, and a view showing a reserved flow is never stored.
     *
     * @param ActorKey $actor The actor whose scope (actor type, actor id, purpose) the operation works on.
     * @param VerificationPurpose $purpose The purpose that, with the actor, identifies the scope.
     * @param ReadConsistencyEnum $consistency `Fresh` (default) or `Cached`.
     *
     * @throws PolicyNotRegisteredException When no policy exists for the pair.
     */
    public function inspect(
        ActorKey $actor,
        VerificationPurpose $purpose,
        ReadConsistencyEnum $consistency = ReadConsistencyEnum::Fresh,
    ): FlowViewDTO;

    /**
     * Reads the newest flow of the scope, ended or not, without deciding anything.
     *
     * It answers what `inspect` cannot once a flow has ended: which flow was the newest, when it started and
     * expires, how many attempts it has left, whether it is live (the rule of `inspect`, a reservation inside its
     * time included) and whether its own attempts ran out. `exhausted` here is about the flow; the scope's shared
     * guess budget is {@see FlowViewDTO::$exhausted}. A flow that was consumed, expired, replaced, invalidated or
     * released with attempts left is not exhausted, and the result does not say which of those happened.
     *
     * The result is eligibility-neutral: it never reveals whether a code exists or was issued. It grants nothing
     * and costs nothing: no attempt is charged, no row is written or locked, and only `verify` accepts a code.
     *
     * It always reads the database, never the read cache, in one statement and therefore one snapshot: a flow
     * replaced meanwhile is seen whole, before or after, never mixed with its successor. Inside an open transaction
     * on the library's connection it sees that transaction's own writes and snapshot.
     *
     * Retention: a flow is known only while its record is kept. `null` means the scope never had a flow or the
     * newest one was deleted by the purge or by erasure; an older flow whose record is still kept is never reported
     * in its place, until a new flow starts.
     *
     * @param ActorKey $actor The actor whose scope (actor type, actor id, purpose) the operation works on.
     * @param VerificationPurpose $purpose The purpose that, with the actor, identifies the scope.
     *
     * @return LatestFlowDTO|null The newest flow, or `null` when the scope has none on record.
     *
     * @throws PolicyNotRegisteredException When no policy exists for the pair.
     */
    public function latestFlow(
        ActorKey $actor,
        VerificationPurpose $purpose,
    ): ?LatestFlowDTO;

    /**
     * Releases one issuance after the consumer confirmed that delivery failed.
     *
     * Call it only on a confirmed failure; after an unknown outcome do not release, and the cooldown stays. It
     * targets exactly the given issuance (flow and fingerprint), so it never affects a newer one, and it does
     * not restore a previous code: the released flow becomes `released` and no live flow remains. The released
     * issuance is excluded from the cooldown ladder up to `maxReleasesPerWindow` but still counts toward the
     * floor, the issuance limits and never alters the guess budget.
     *
     * @param IssuedCode $issued The issuance to release; kept out of stack traces because it holds the raw code.
     * @param TransactionOwnershipEnum $ownership `Library` (default) or `Consumer`.
     *
     * @return bool `true` when the issuance was released; `false` when it was not (for example already consumed,
     *              no longer the live flow, or not a genuine issuance: its raw code must re-derive the stored
     *              fingerprint, so a copied fingerprint alone releases nothing).
     *
     * @throws PolicyNotRegisteredException When no policy is registered for the flow's actor type and purpose.
     * @throws ReleaseNotAllowedException For an eligibility-neutral policy.
     * @throws VerificationKeyUnavailableException When the key of the stored fingerprint is unavailable; nothing is released.
     * @throws ActiveTransactionException With `Library` ownership inside an open transaction.
     * @throws NoActiveTransactionException With `Consumer` ownership without an open transaction.
     */
    public function releaseIssuance(
        #[SensitiveParameter]
        IssuedCode $issued,
        TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library,
    ): bool;

    /**
     * Invalidates every live flow of the actor (`open`, `active` and `consuming`) so no code is issued or
     * accepted afterwards. It keeps every protection record inside its window.
     *
     * With a purpose it is atomic for that scope. Without one it visits the actor's scopes in a fixed order and
     * is atomic per scope, not for the actor: a flow started in a scope not yet visited, or after its visit, is
     * not invalidated. A consumer that needs a stronger guarantee blocks `startFlow` and `verify` for the account
     * first, then calls this. The library never invalidates on its own initiative.
     *
     * @param ActorKey $actor The actor whose live flows are invalidated.
     * @param VerificationPurpose|null $purpose One purpose, or `null` for all of the actor's purposes.
     * @param TransactionOwnershipEnum $ownership `Library` (default) or `Consumer`.
     *
     * @return InvalidationReportDTO The number of flows invalidated and whether dropping cached views failed after
     *                            commit (the invalidation stands either way).
     *
     * @throws ActiveTransactionException With `Library` ownership inside an open transaction.
     * @throws NoActiveTransactionException With `Consumer` ownership without an open transaction.
     */
    public function invalidateAllFor(
        ActorKey $actor,
        ?VerificationPurpose $purpose = null,
        TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library,
    ): InvalidationReportDTO;

    /**
     * Erases every verification record of the actor: codes, flows, ledger entries and scopes, per scope under its
     * lock, in batches. A flow whose row another transaction holds is skipped and tried again a few times; when it
     * stays locked the report's `database` is `Failed` and the row remains until a rerun. The operation is idempotent,
     * safe to rerun after an interruption, and runs only in library-owned transactions (never inside an open one).
     *
     * The report covers the database, the optional read cache and the throttle separately; complete erasure is claimed
     * only when `isComplete()` is true. A rerun retries `Failed` components and can fail again, so its report is
     * checked; `NotErasable` is not changed by a rerun. A failure part-way propagates instead of a report: what was
     * erased stays erased, and a drop of the actor's cached views is attempted first. Erasing removes the actor's
     * protection history, so a later use of the same id starts fresh; the consumer decides when to erase, and must
     * stop `startFlow` and `verify` for the id first, because a call during or after erasure creates new state.
     *
     * @param ActorKey $actor The actor to erase, in every scope it has, whatever the purpose.
     *
     * @throws ActiveTransactionException Inside an open transaction.
     */
    public function eraseActor(ActorKey $actor): ErasureReportDTO;
}
