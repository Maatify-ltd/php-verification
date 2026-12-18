# Package Reference — maatify/php-verification

> **Status: public contract declared and schema defined; no engine.** This reference describes the interfaces, types and documented semantics that exist in `src/`. Nothing here is a behavior a consumer can rely on yet: there is no engine and no release. The schema DDL exists (see the status table) and is verified only for its constraints. Each operation is marked below with the stage that will implement it; a behavior is documented as working only after that stage proves it.

## Scope

A reusable PHP library for one-time verification flows built on a generic actor model `(actor_type, actor_id)`. It is a standalone Composer package and has no Host dependency. The approved design baseline is [`docs/design.md`](docs/design.md); it is a design record and not an API reference. This document is the authority for the declared contract.

## Contract status

| Area | State | Filled by |
|---|---|---|
| Public contract: operations, value objects, policy, results, enums, exceptions, extension points | **Declared and installable** as public symbols (autoloaded from an installed package and consumed by the CVH); signatures frozen at the interface level by `PublicSurfaceTest` for gate G1 review. **Provisional, unreleased**: no supported release exists and there is no compatibility commitment | P1 |
| Schema: logical names and the `consume_unconfirmed` state | **Reconciled** in [`schema/README.md`](schema/README.md) | P1 |
| Schema DDL and constraints (`schema/001_verification_tables.sql`) | **Defined and verified on MariaDB 11.4**: every constraint has a RED and a GREEN integration test; applied by the host, no migration runner; other engines not claimed | P2 |
| Repositories (`src/Persistence/`, `@internal`): named PDO SQL for scopes, flows and codes | **Defined and verified** as storage primitives only (conditional transitions, scope lock, typed reads); they are not public API and carry no flow logic | P2 |
| Behavior of the operations (flows, cooldown ladder, guess budget, consume modes) | **Not implemented** | P3–P5 |
| Optional Redis read cache adapters | Not implemented | P6 |
| Runtime security and Host responsibilities | Not defined | P7 |

The contract fixes the shape and the documented semantics so the engine can be built against it. Three things are kept distinct: (1) the symbols are **available and installable** now, which is why the CVH proves their loading and consumability; (2) the contract is **provisional and unreleased**: it is declared to no consumer as supported, and no silent or retroactive reclassification applies (Package Building §3, `PROVISIONAL_EXPOSURE` terminology); (3) **gate G1** is the review that freezes the interface shape for the build, not a release or a compatibility commitment. The pinned Public Contract Evolution rules are applied as they become applicable at the first supported release; no separate compatibility policy is invented here.

## Requirements

- PHP `^8.4`; `ext-pdo` and `ext-pdo_mysql`.
- Primary database: MariaDB 11.4 (verified in CI as an environment capability).
- Declared dependencies: `maatify/exceptions` (consumed now: every exception extends its hierarchy), `maatify/php-persistence`, `maatify/shared-common`, `psr/log` (declared, **not consumed by package code yet**; they are consumed when the engine that needs them exists, and a dependency with no runtime reason is removed then). `maatify/shared-common` (`ClockInterface`) is not referenced by any contract type: the plan lists it as a P1 type, but its runtime consumption is deferred to the engine's construction (P3, plan §3), where it is first proven; no placeholder import is added.

## Public contract

Namespace `Maatify\Verification\`.

### Operations — `VerificationServiceInterface`

A verification flow is the unit managed for one scope `(actor type, actor id, purpose)`. A flow is live while `open`, `active` or `consuming`; at most one flow is live per scope. Every operation below is **declared only**.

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

**Default actor type (D11), decided at this stage.** The service entrypoint stays explicit: every operation takes an `ActorKey`, so the core always works with an explicit type and a stored row always carries its type. The optional default is applied by one pure resolver, `ActorKeyFactory::make($actorId, ?ActorType)`, which fails closed with `ActorTypeRequiredException` when no type and no default exist, and (when given the policy registry) refuses a default that no policy registers. It is not a second engine and reads or writes nothing. The default is safe only when all consumers share one id space. The fingerprint scheme is defined by the stage that implements it (P3).

## Verification of the contract

- Unit tests pin the signatures of every exposed interface (`tests/Unit/Contract/PublicSurfaceTest.php`), and cover the constructors and invariants of the value, policy and result types, the identity rules, the policy constraints, the secrecy of secret-carrying types and the exception hierarchy.
- The Consumer Verification Harness (`composer verify:consumer`, two clean states) loads the contract through the production autoloader of an installed package, builds policies, and implements the extension points from outside the package. It proves loading and consumability, not engine behavior.

## Distribution

The distributed archive excludes repository-only governance assets (`AGENTS.md`, `.agents/`, `.claude/`, `docs/php-engineering-standards/`, `docs/decisions/`) through `.gitattributes`. Retained documentation links to them only through absolute repository URLs.

## Security and trust boundaries

Declared guarantees (a code is never logged or serialized, a throttle fails closed, a policy cannot weaken a protection) are enforced by the contract types above where they are types. Every guarantee that depends on behavior is a design intent until its stage proves it, and is qualified in P7. Until an engine exists the package offers no supported behavior to rely on, and nothing here is a security guarantee of a running system.
