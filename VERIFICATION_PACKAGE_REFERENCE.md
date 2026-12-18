# Package Reference — maatify/php-verification

> **Status: public contract declared, schema defined, core engine (`ImmediateConsume`) with invalidation, erasure and the purge implemented; unreleased.** This reference describes the interfaces, types and documented semantics that exist in `src/`. The six core operations, `invalidateAllFor` and `eraseActor` are implemented by `CoreVerificationService`, and the purge by `PurgeExpiredCodes`; all are proven by Unit and Integration tests (the first six also by the Consumer Verification Harness). The remaining operations and `TransactionalConsume` are not implemented. There is no supported release and no compatibility commitment. Each operation is marked below with the stage that implements it; a behavior is documented as working only after that stage proves it.

## Scope

A reusable PHP library for one-time verification flows built on a generic actor model `(actor_type, actor_id)`. It is a standalone Composer package and has no Host dependency. The approved design baseline is [`docs/design.md`](docs/design.md); it is a design record and not an API reference. This document is the authority for the declared contract.

## Contract status

| Area | State | Filled by |
|---|---|---|
| Public contract: operations, value objects, policy, results, enums, exceptions, extension points | **Declared and installable** as public symbols (autoloaded from an installed package and consumed by the CVH); signatures frozen at the interface level by `PublicSurfaceTest` for gate G1 review. **Provisional, unreleased**: no supported release exists and there is no compatibility commitment | P1 |
| Schema: logical names and the `consume_unconfirmed` state | **Reconciled** in [`schema/README.md`](schema/README.md) | P1 |
| Schema DDL and constraints (`schema/001_verification_tables.sql`) | **Defined and verified on MariaDB 11.4**: every constraint has a RED and a GREEN integration test; applied by the host, no migration runner; other engines not claimed | P2 |
| Repositories (`src/Persistence/`, `@internal`): named PDO SQL for scopes, flows and codes | **Defined and verified** as storage primitives only (conditional transitions, scope lock, typed reads); they are not public API and carry no flow logic | P2 |
| Core engine, `ImmediateConsume` (`CoreVerificationService`): `startFlow`, `materialize`, `issue`, `verify`, `inspect`, `releaseIssuance`; HMAC fingerprint with HKDF; cooldown ladder and floor; shared guess budget; `TableBackedIssuanceThrottle` and `NullThrottle` | **Implemented and verified** on MariaDB 11.4: constraint-level and behavior tests, real multi-process concurrency for the pairs that do not involve a reservation, mutation checks recorded in the stage evidence. See [The core engine](#the-core-engine) for what is and is not covered | P3 |
| `invalidateAllFor`, `eraseActor` (`CoreVerificationService`) and the periodic purge (`PurgeExpiredCodes`, with `PurgeReport` and `RetentionTooShortException`); the ownership tests of D18 for every operation that exists | **Implemented and verified** on MariaDB 11.4: behavior tests, real multi-process concurrency for Materialize x Invalidate, Invalidate x Verify, Invalidate x Start, Erase x (Start, Materialize, Verify), Erase x Purge, Purge x Start, Purge x Verify, and `SKIP LOCKED` never waiting on a locked row; mutation checks recorded in the stage evidence. See [Invalidation, erasure and the purge](#invalidation-erasure-and-the-purge) | P4 |
| `finalizeConsumption`, `releaseConsumption`, `TransactionalConsume` and D18 test (8) (which needs `finalizeConsumption`) | **Not implemented**; `CoreVerificationService` does not implement `VerificationServiceInterface` until they exist | P5 |
| Optional Redis read cache adapters | Not implemented | P6 |
| Runtime security and Host responsibilities | Not defined | P7 |

The contract fixes the shape and the documented semantics so the engine can be built against it. Three things are kept distinct: (1) the symbols are **available and installable** now, which is why the CVH proves their loading and consumability; (2) the contract is **provisional and unreleased**: it is declared to no consumer as supported, and no silent or retroactive reclassification applies (Package Building §3, `PROVISIONAL_EXPOSURE` terminology); (3) **gate G1** is the review that freezes the interface shape for the build, not a release or a compatibility commitment. The pinned Public Contract Evolution rules are applied as they become applicable at the first supported release; no separate compatibility policy is invented here.

## Requirements

- PHP `^8.4`; `ext-pdo` and `ext-pdo_mysql`.
- Primary database: MariaDB 11.4 (verified in CI as an environment capability).
- Declared dependencies, all consumed by package code now: `maatify/exceptions` (every exception extends its hierarchy), `maatify/php-persistence` (`PdoTransactionRunner` runs every library-owned transaction; the optional deadlock replay is that package's behavior and is proven in its own suite, while this package proves only that the allowance is passed on and its 0 to 3 bound is enforced), `maatify/shared-common` (`ClockInterface`: the engine's only source of time), `psr/log` (`LoggerInterface`: infrastructure failures and an unreleased flow are logged without secrets).

## Public contract

Namespace `Maatify\Verification\`.

### Operations — `VerificationServiceInterface`

A verification flow is the unit managed for one scope `(actor type, actor id, purpose)`. A flow is live while `open`, `active` or `consuming`; at most one flow is live per scope. The contract below is declared on `VerificationServiceInterface`; the *Implemented by* column says which stage provides each operation, and `CoreVerificationService` provides the P3 and P4 ones (it does not implement the interface until the rest exist).

| Operation | Returns | Transaction ownership | Implemented by |
|---|---|---|---|
| `startFlow(ActorKey, VerificationPurpose, IssueMode, TransactionOwnership)` | `StartOutcome`: `Started`, `CooldownActive`, `AlreadyActive` | `Library` (default) or `Consumer` | P3 |
| `materialize(FlowId)` | `IssuedCode` | `Library` only | P3 |
| `issue(ActorKey, VerificationPurpose, IssueMode)` | `IssueOutcome`: `Issued`, `CooldownActive`, `AlreadyActive` | `Library` only | P3 |
| `verify(ActorKey, VerificationPurpose, string $code, ?FlowId, ConsumeMode)` | `VerificationSuccess` (every failure is an exception) | `Library` only | P3 (`ImmediateConsume`), P5 (`TransactionalConsume`) |
| `finalizeConsumption(ConsumeReservation)` | `CacheInvalidationHandle` (throws `ConsumptionNotReservedException` when nothing changed) | `Consumer` only | P5 |
| `releaseConsumption(ConsumeReservation)` | `bool` | `Library` only | P5 |
| `inspect(ActorKey, VerificationPurpose, ReadConsistency)` | `FlowView` | read | P3 (`Fresh`), P6 (`Cached`) |
| `releaseIssuance(IssuedCode, TransactionOwnership)` | `bool` | `Library` (default) or `Consumer` | P3 |
| `invalidateAllFor(ActorKey, ?VerificationPurpose, TransactionOwnership)` | `InvalidationReport` (flows invalidated, cache cleanup status) | `Library` (default) or `Consumer` | P4 |
| `eraseActor(ActorKey)` | `ErasureReport` | `Library` only | P4 |

The full semantics (failure model, charging rules, neutrality, ownership) are in the DocBlocks of the interface; the design in [`docs/design.md`](docs/design.md) §3 is the rationale.

### Value types

- `ActorKeyFactory` (D11 default resolution, see below), `ActorType` (`[a-z][a-z0-9_]*`, at most 32 bytes), `VerificationPurpose` (same pattern, at most 64 bytes), `ActorKey` (type plus an id matching `[A-Za-z0-9._:-]{1,64}`), `FlowId` (positive integer). Comparison is byte-exact and case-sensitive; nothing is normalized silently. `ActorKey::canonical()` is the length-prefixed form `v1:<len(type)>:<type>:<len(id)>:<id>` that is unambiguous across actors.
- `VerificationPolicy` (immutable, validated on construction) and `VerificationPolicyRegistry` keyed by `(actor type, purpose)`; an unregistered pair fails closed. The constructor refuses a policy that would cancel a protection (descending or empty cooldown ladder, a ladder step over 900 seconds, a cooldown window shorter than the ladder, a budget below the attempt limit, a release allowance on an eligibility-neutral policy, a live-flow limit other than 1).

### Results and enums

`Started`, `CooldownActive`, `AlreadyActive` (both may name the current flow), `Issued`, `IssuedCode`, `VerificationSuccess`, `ConsumeReservation`, `FlowView` (a list of at most one `LiveFlow` in this version), `InvalidationReport`, `ErasureReport`; `FlowState` (ten states; storage spelling in `schema/README.md`), `IssueMode`, `ConsumeMode`, `TransactionOwnership`, `CodeKind`, `ReadConsistency`, `ErasureStatus`.

`IssuedCode` and `ConsumeReservation` carry secrets: they are not `Stringable`, cannot be serialized, are redacted in `var_dump` and `print_r`, and are marked `#[SensitiveParameter]` wherever they are passed in. `var_export` and an `(array)` cast read raw properties and are not covered, so a secret must not be exported or logged. `FlowView` is eligibility-neutral by shape: it has no field about the existence of a code.

### Extension points

- `IssuanceThrottleInterface` (and the optional `ErasableIssuanceThrottleInterface`): consumes an attempt, never refunds after commit, atomic, fails closed.
- `HashKeyProviderInterface`: versioned master keys of at least 32 bytes, generated by a secure random source or a secrets manager.
- `CacheInvalidationHandle`: returned by `finalizeConsumption`; the consumer calls it after its own commit.
- `VerificationReadCacheInterface`: optional read acceleration for display only; never read for a decision; `put` must be an atomic compare-and-set on the actor generation.

### Exceptions

All extend the `maatify/exceptions` hierarchy and implement `VerificationExceptionInterface`, so category and HTTP status come from that hierarchy and the package adds no HTTP layer. No message, metadata or trace argument carries a raw code or key.

| Family | Exceptions |
|---|---|
| Format and policy | `ActorTypeRequiredException`, `InvalidIdentifierException`, `InvalidPolicyException`, `UnsupportedPolicyException`, `PolicyNotRegisteredException` |
| Verification outcome | `InvalidVerificationCodeException`, `VerificationCodeExpiredException`, `VerificationAttemptsExhaustedException`, `VerificationBudgetExhaustedException` (with `retryAfterSeconds`), `FlowIdRequiredException` (reserved) |
| Throttle | `VerificationRateLimitedException` (with `retryAfterSeconds`) |
| Flow state | `ConsumptionNotReservedException`, `ReservationSupersededException`, `ReservationExpiredException`, `FlowInvalidatedException`, `FlowExhaustedException`, `FlowAlreadyMaterializedException`, `ReleaseNotAllowedException` |
| Transactions | `ActiveTransactionException`, `NoActiveTransactionException` |
| Infrastructure | `VerificationInfrastructureException` (database error, lock timeout, failed or unknown commit, failing throttle backend) and its subclass `VerificationKeyUnavailableException` |

### Not decided in this stage

**Default actor type (D11), decided at this stage.** The service entrypoint stays explicit: every operation takes an `ActorKey`, so the core always works with an explicit type and a stored row always carries its type. The optional default is applied by one pure resolver, `ActorKeyFactory::make($actorId, ?ActorType)`, which fails closed with `ActorTypeRequiredException` when no type and no default exist, and (when given the policy registry) refuses a default that no policy registers. It is not a second engine and reads or writes nothing. The default is safe only when all consumers share one id space. The fingerprint scheme is specified in [The core engine](#the-core-engine).

## The core engine

`Maatify\Verification\Engine\CoreVerificationService` (public) implements the P3 operations in `ImmediateConsume` mode. Constructor: `PDO` (exception error mode), `VerificationPolicyRegistry`, `HashKeyProviderInterface`, `ClockInterface`, optional `IssuanceThrottleInterface` (default: the built-in table-backed one), optional PSR-3 logger, and `maxDeadlockRetries` (0 to 3, default 2). Its `verify` takes no consume mode; it does not implement `VerificationServiceInterface` (see the status table).

- **One lock point.** Every operation takes the scope row's lock first (creating the row if absent), then reads flows and codes; the same scope is therefore fully serialized. A flow's ledger row is read under that lock. An operation that starts from a flow id (`materialize`, `releaseIssuance`) reads the flow without a lock, locks its scope, and reads it again under the lock; `verify` with a flow id locks the actor's scope first and takes the flow's lock only when the flow belongs to that scope.
- **Refusals keep their effect.** A transaction callback returns its verdict; refusals that must persist (a charged failure, an ended flow) are thrown only after the commit. Anything else that escapes a callback (database error, lock timeout, missing key, failed commit) rolls everything back, charges nothing, returns no raw code and reaches the caller as `VerificationInfrastructureException`, with the cause chained.
- **Time** is read from the injected clock once per operation (the built-in throttle receives that instant; `issue` is two operations, `startFlow` then `materialize`, each with its own read) and stored as UTC `DATETIME(6)`. The clock is the engine's only source of time.
- **Codes.** An OTP is `codeLength` decimal digits drawn with `random_int` (leading zeros kept); a token is `codeLength` random bytes from `random_bytes`, as unpadded base64url. No fallback source exists.
- **Fingerprint.** `HMAC-SHA-256` over a frame of length-prefixed fields (4-byte big-endian length each): the tag `maatify/php-verification/hmac/v1`, actor type, actor id, purpose, flow id, kind, key version, code. The key is `HKDF-SHA-256(master, 32, frame(tag, kind, key version))`. Masters under 32 bytes or unavailable keys raise `VerificationKeyUnavailableException` (no key material, no cause attached). Each stored fingerprint carries its key version, so an old version keeps verifying while its master key is available. A fingerprint binds the flow; whether an old flow accepts a code is decided by its state, never by the fingerprint.
- **Start.** Expired live flows are ended `expired`; the cooldown is checked, then the built-in throttle (inside the transaction), then the mode: `ReplaceActive` supersedes the oldest live flow, `OnlyIfNoActive` returns `AlreadyActive`. A replacement throttle is called once before the transaction and its attempt is not refunded. With `Consumer` ownership the flow joins the consumer's transaction: the library neither begins nor commits.
- **Issue.** `issue` is `startFlow` then `materialize`, two transactions. If the second fails, the engine ends the flow `released` only while it is still `open`: a raw code is returned only after its transaction commits and that same transaction makes the flow `active`, so an `open` flow never had a code issued, and a second stage that did commit (even when its commit's answer was lost) is `active` and is left untouched, counted by the cooldown until it expires.
- **Cooldown.** From the ledger entries inside the cooldown window: each entry is one ladder step, except that the oldest `maxReleasesPerWindow` entries in state `released` are not counted; with `n` counted steps the next start waits `schedule[min(n, steps) - 1]` seconds after the last counted step; the floor (first schedule value after the most recent entry of any state) always holds. The oldest-first choice of which released entries are free is an implementation decision of this stage.
- **Throttle.** `NullThrottle` disables only this layer: the cooldown ladder, the floor and the guess budget stay active. The built-in throttle counts the actor's flows in every state for each `window => allowed` pair of the policy and refuses with the exact wait; it is the only throttle evaluated inside the transaction.
- **Guess budget.** `failure_total` and `failure_base` on the scope row; the count is their difference, and zero once its fixed window has ended. A window starts when a failure is recorded at count zero; a success resets the budget (`failure_base = failure_total`, no window); a refusal because of the budget charges nothing and compares nothing.
- **Verify.** Failures follow the table of design 3.7: no live flow, expired flow (ended `expired`), exhausted attempts, wrong code, a flow without a code yet (charged like a wrong code), a reserved flow (neutral refusal) are all charged to the shared budget; the flow ends `exhausted` when its attempts reach their limit; a missing key rolls back without charging. When there is no stored code to compare, one fingerprint and one constant-time comparison are still performed.
- **Release.** `releaseIssuance` ends the live `active` flow as `released` only for a genuine issuance: the issuance's fingerprint must equal the stored one and its raw code must re-derive that fingerprint with the stored kind and key version (the fingerprint alone is not a capability, and nothing the caller states about kind or key version is authority); it returns `false` for anything else (consumed, replaced, expired, forged fingerprint or code), and a missing key is an infrastructure fault that releases nothing and throws `ReleaseNotAllowedException` for an eligibility-neutral policy.
- **Inspect.** A read of the live flows (expiry judged on the clock), whether the budget is exhausted and when a new flow may start; it never writes and never creates a scope. `Cached` is served from the database until a read cache exists.

Not covered by this stage: reservations (`consuming`, which no operation of the engine creates yet), the read cache, qualification on other database engines, and the eligibility-neutrality timing gate (D15).

## Invalidation, erasure and the purge

`CoreVerificationService` takes an optional `VerificationReadCacheInterface` as its last constructor argument; without one the cache parts of the reports are `NotApplicable`.

- **`invalidateAllFor`.** Under each scope's lock every live flow (`open`, `active`, `consuming`) becomes `invalidated`, releases its slot and loses any reservation proof; the ledger, the stored codes and the budget are kept, so an invalidated code is dead, a guess with it is charged like any wrong code, and the cooldown still holds. It never creates a scope and needs no registered policy (a purpose that was removed can still be invalidated). With a purpose it is atomic for that scope; without one it visits the actor's scopes in the order of their ids, each atomic under its own lock but not atomic as a whole. With `Library` ownership every scope is its own committed transaction and the cache is dropped after the commit (a failure to drop is reported as `cacheCleanupFailed` and never undoes the invalidation), and also when a later scope fails after earlier ones committed, so what did commit never leaves a stale cached view (the original failure is the one raised); with `Consumer` ownership all scopes join the consumer's transaction and the consumer drops cached views itself, because the library cannot know when that transaction commits.
- **`eraseActor`** (`Library` ownership only; refused inside an open transaction). Per scope under its lock, in batches of 100: the rows are picked with `FOR UPDATE SKIP LOCKED` and deleted by primary key, codes first, then flows (`consuming` ones included), then the scope row once it has none. A flow row, or the stored code row of a flow, that another transaction holds is skipped, never waited for (a flow whose code is locked is deferred whole, so no ledger/code pair is left half-erased); each pass over a scope pages forward by id, so a page whose rows are all deferred cannot hide eligible rows behind it; when rows are still held after three consecutive passes that deleted nothing, the report says `database: Failed` (the rows that could be erased were) and a rerun (idempotent) finishes it. The scope row itself is waited for up to the connection's lock timeout. The report keeps the three components apart: `database`, `cache` (`NotApplicable` without a cache; `Failed` when dropping it failed) and `throttle` (`NotApplicable` for the built-in throttle, whose data is in the library's tables, and for `NullThrottle`; `Erased`/`Failed` for a replacement implementing `ErasableIssuanceThrottleInterface`; `NotErasable` for one that does not). `isComplete()` is true only when every component is `Erased` or `NotApplicable`.
- **The purge** (`Maatify\Verification\Engine\PurgeExpiredCodes`, scheduled by the host; the library never runs it itself; library-owned transactions only). `run(retentionSeconds)` first ends live flows past their time (`open`/`active` become `expired`, a `consuming` flow past its reservation end becomes `consume_unconfirmed`), per scope under that scope's lock, skipping a scope another transaction holds and any flow row a consumer holds (`FOR UPDATE SKIP LOCKED`, so a pending reservation is never waited for). It then deletes, in `SKIP LOCKED` batches by primary key (a flow whose ledger row or stored code row is held elsewhere is deferred whole), ended flows created before `now - retention` with their codes, except a `consumed` flow whose budget reset is still pending (its `budget_mark` is above the scope's `failure_base`). Last, it deletes a scope row only when no ledger row refers to it and its budget window is over. Each phase pages forward by id (scopes for the first, flows for the second), so a candidate it had to skip or defer never hides the eligible ones behind it, and a run is bounded by `maxBatches` pages of `batchSize` rows per phase; what the ceiling leaves is taken by the next run. A live flow is never deleted. A retention shorter than `minimumRetentionSeconds()` (the longest of the cooldown window, the budget window and the issuance windows of the registered policies) is refused with `RetentionTooShortException` before anything changes, because those counters read the ledger; raise the retention before raising a window. A concurrent operation that finds the scope it just created gone re-creates and re-locks it (up to three attempts in a library-owned transaction) and otherwise fails closed.

## Verification of the contract

- Unit tests pin the signatures of every exposed interface (`tests/Unit/Contract/PublicSurfaceTest.php`), and cover the constructors and invariants of the value, policy and result types, the identity rules, the policy constraints, the secrecy of secret-carrying types and the exception hierarchy.
- The Consumer Verification Harness (`composer verify:consumer`, two clean states) loads the contract through the production autoloader of an installed package, builds policies, implements the extension points from outside the package, applies the shipped schema, and runs a realistic workflow through `CoreVerificationService` (issue, cooldown refusal, inspect, wrong code, correct code, replay) with the observable results checked.

## Distribution

The distributed archive excludes repository-only governance assets (`AGENTS.md`, `.agents/`, `.claude/`, `docs/php-engineering-standards/`, `docs/decisions/`) through `.gitattributes`. Retained documentation links to them only through absolute repository URLs.

## Security and trust boundaries

Declared guarantees (a code is never logged or serialized, a throttle fails closed, a policy cannot weaken a protection) are enforced by the contract types above where they are types. Every guarantee that depends on behavior is a design intent until its stage proves it, and is qualified in P7. The core engine is implemented but unreleased and unqualified: no statement here is a security guarantee of a running system until the qualification stage (P7) and a supported release.
