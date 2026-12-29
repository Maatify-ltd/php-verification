# Package Reference — maatify/php-verification

> **Status: the public contract of Release Candidate `1.0.0-rc.1`.** Published on [Packagist](https://packagist.org/packages/maatify/php-verification) on 2026-12-29. All twelve operations, both consume modes, invalidation, erasure, the purge, the management search, the optional read cache and the optional Redis layer are implemented and covered by Unit and Integration tests and by the Consumer Verification Harness. A release candidate carries no Stable compatibility commitment. A behavior is documented as working only where a test proves it.

## Scope

A reusable PHP library for one-time verification flows built on a generic actor model `(actor_type, actor_id)`. It is a standalone Composer package and has no Host dependency. This document is the only authority for the declared contract. The reasons behind it are in [`docs/design.md`](https://github.com/Maatify-ltd/php-verification/blob/main/docs/design.md), which is not an API reference; where the two differ, this document decides. Related material: [`docs/guides/USAGE_GUIDE.md`](docs/guides/USAGE_GUIDE.md) (task-oriented walkthroughs), [`examples/`](examples/) (runnable files) and [`schema/README.md`](schema/README.md) (storage).

## Contract status

| Area | State |
|---|---|
| Public contract: operations, value objects, policy, results, enums, exceptions, extension points | **Declared and installable**; signatures pinned by `PublicSurfaceTest` and consumed from an installed package by the Consumer Verification Harness. **Release candidate**: no Stable compatibility commitment |
| Schema and DDL (`schema/001_verification_tables.sql`) | **Verified on MariaDB 11.4**: every constraint has a RED and a GREEN integration test; applied by the host, no migration runner; other engines not claimed. Logical names in [`schema/README.md`](schema/README.md) |
| Repositories (`src/Repository/Pdo/`, `@internal`) | Storage primitives only (conditional transitions, scope lock, typed reads); not public API, no flow logic |
| Core operations in `ImmediateConsume`: `startFlow`, `materialize`, `prepareWithoutCode`, `issue`, `verify`, `inspect`, `latestFlow`, `releaseIssuance`; fingerprint, cooldown, guess budget, `TableBackedIssuanceThrottle`, `NullThrottle` | **Implemented and verified** on MariaDB 11.4 with constraint-level, behavior and multi-process concurrency tests. See [The core engine](#the-core-engine) |
| `invalidateAllFor`, `eraseActor` and the purge (`PurgeExpiredCodes`) | **Implemented and verified**, including concurrency against the other operations and `SKIP LOCKED` never waiting. See [Invalidation, erasure and the purge](#invalidation-erasure-and-the-purge) |
| `TransactionalConsume`: `finalizeConsumption`, `releaseConsumption`, the bounded reservation, `consume_unconfirmed`, the pending budget reset | **Implemented and verified** with two-connection tests, multi-process races and a fault-injecting proxy around the COMMIT. See [TransactionalConsume](#transactionalconsume) |
| Management search: `searchFlows`, `searchScopes`, their criteria, items and `FlowStatusEnum` | **Implemented and verified** on MariaDB 11.4: filters, paging, sorting, statuses at the time of the read and the guess budget that `verify` enforces. See [Management search](#management-search) |
| Optional read cache (`inspect(..., Cached)`), `InMemoryReadCache`, `ReadCacheConformance` | **Implemented and verified**, with a negative control per conformance rule. See [The optional read cache](#the-optional-read-cache) |
| Optional Redis layer (`Maatify\Verification\Adapter\Redis\`): cache, throttle, script port, two client bridges | **Implemented and verified** on Redis 7.4; ships dormant (`suggest` only). See [The optional Redis layer](#the-optional-redis-layer) |
| Qualification: neutrality, timing, single time source, dependency boundary, PHP matrix and interpreter check, examples, consumer harness | **Implemented and verified**; see [Qualification and supported platforms](#qualification-and-supported-platforms). Passing them does not publish a version |
| Runtime security and Host responsibilities | **Defined** in [Security and trust boundaries](#security-and-trust-boundaries) and the [Usage Guide](docs/guides/USAGE_GUIDE.md) |

The contract fixes the shape and the documented semantics. Three things are kept distinct: (1) the symbols are **available and installable**, which the Consumer Verification Harness proves by using them from an installed package; (2) the contract is that of a **release candidate**: it can still change before the first Stable release, and it does not establish a supported Stable release line; (3) the signatures are pinned for review, which is not a release or a compatibility commitment. The pinned [Public Contract Evolution Standard](https://github.com/Maatify-ltd/php-verification/blob/main/docs/php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) applies to it: the effect of a change on consumers is classified before the change is made, and the change is recorded in the [Changelog](CHANGELOG.md). The contract in `1.0.0-rc.1` is the first versioned baseline, under §3.4 of that Standard. No separate compatibility policy is invented here.

## Requirements

- PHP `^8.4`; `ext-ctype`, `ext-pdo` and `ext-pdo_mysql`.
- Primary database: MariaDB 11.4 (verified in CI as an environment capability).
- Declared dependencies, all used by package code: `maatify/exceptions` (every exception extends its hierarchy), `maatify/php-persistence` (`PdoTransactionRunner` runs every library-owned transaction; the optional deadlock replay is that package's behavior and is proven in its own suite, while this package proves only that the allowance is passed on and its 0 to 3 bound is enforced; `PdoPaginator` pages the [management search](#management-search), with its `PageRequest` as input and its `PageResultDTO` as output), `maatify/shared-common` (`ClockInterface`: the engine's only source of time), `psr/log` (`LoggerInterface`: infrastructure failures and an unreleased flow are logged without secrets).

## Public contract

Namespace `Maatify\Verification\`.

### Operations — `VerificationServiceInterface`

A verification flow is the unit managed for one scope `(actor type, actor id, purpose)`. A flow is live while `open`, `active` or `consuming`; at most one flow is live per scope. The contract below is declared on `VerificationServiceInterface` and provided by `CoreVerificationService`, which you create with `VerificationFactory::fromPdo()`.

| Operation | Returns | Transaction ownership |
|---|---|---|
| `startFlow(ActorKey, VerificationPurpose, IssueModeEnum, TransactionOwnershipEnum)` | `StartOutcomeInterface`: `StartedDTO`, `CooldownActiveDTO`, `AlreadyActiveDTO` | `Library` (default) or `Consumer` |
| `materialize(FlowId)` | `IssuedCode` | `Library` only |
| `prepareWithoutCode(FlowId)` | nothing; the flow never accepts a code | `Library` only |
| `issue(ActorKey, VerificationPurpose, IssueModeEnum)` | `IssueOutcomeInterface`: `IssuedDTO`, `CooldownActiveDTO`, `AlreadyActiveDTO` | `Library` only |
| `verify(ActorKey, VerificationPurpose, string $code, ?FlowId, ConsumeModeEnum)` | `VerificationSuccessDTO` (every failure is an exception) | `Library` only |
| `finalizeConsumption(ConsumeReservation)` | `CacheInvalidationHandleInterface` (throws `ConsumptionNotReservedException` when nothing changed) | `Consumer` only |
| `releaseConsumption(ConsumeReservation)` | `bool` | `Library` only |
| `inspect(ActorKey, VerificationPurpose, ReadConsistencyEnum)` | `FlowViewDTO` | read |
| `latestFlow(ActorKey, VerificationPurpose)` | `LatestFlowDTO`, or `null` when the scope has no flow on record | read |
| `releaseIssuance(IssuedCode, TransactionOwnershipEnum)` | `bool` | `Library` (default) or `Consumer` |
| `invalidateAllFor(ActorKey, ?VerificationPurpose, TransactionOwnershipEnum)` | `InvalidationReportDTO` (flows invalidated, cache cleanup status) | `Library` (default) or `Consumer` |
| `eraseActor(ActorKey)` | `ErasureReportDTO` | `Library` only |

The DocBlocks of the interface state the semantics operation by operation (failure model, charging rules, neutrality, ownership) and must agree with this document; the design in [`docs/design.md`](https://github.com/Maatify-ltd/php-verification/blob/main/docs/design.md) §3 is the rationale.

### Management search

`VerificationManagementQueryInterface` is the read-only operator side: paginated search over the state of every actor, so that a Host never queries the tables. Create it with `VerificationFactory::managementFromPdo($pdo, $policies, $clock)`, with the policies and the clock of the service.

| Operation | Criteria | One item |
|---|---|---|
| `searchFlows(FlowSearchCriteria)` | actor type, actor id (exact or prefix), purpose, flow id, statuses, started, expiry and recorded-end windows, attempts used | `FlowListItemDTO` |
| `searchScopes(ScopeSearchCriteria)` | actor type, actor id (exact or prefix), purpose, first-seen window, whether a flow is live, guess budget used up, attempts counted (at least, at most) | `ScopeListItemDTO` |

Both return the `PageResultDTO` of `maatify/php-persistence`: the page, `total` (every record) and `filtered` (every match), so a count for any selection is the `filtered` of its first page. There is no separate aggregate call.

**Filters.** Every filter is optional and the given ones are combined with AND. Time windows are half-open: `...From` is included, `...Until` is not, and a bound in any time zone is that instant, which must lie within the years 1000 to 9999 in UTC. Actor ids and prefixes are byte-exact; `_` in a prefix is an ordinary character. A malformed id or prefix, an empty window or range, a bound outside those years, a negative number of attempts, `minCountedAttempts` under 1, and an empty or wrongly typed status list are refused (`InvalidValueException`).

**Paging and sorting.** The page size is 1 to 200 and 20 when none is given; a page past the last one reads as the first; an unknown sort key or direction falls back to the default, newest first. Flows sort by `id`, `created_at`, `expires_at`, `ended_at`, `flow_attempts` or `actor_id`; scopes by `id`, `created_at`, `actor_id` or `counted_attempts`, where a scope with no registered policy sorts below every count. Equal values go newest first.

**Flow status.** `FlowStatusEnum` is what a flow is at the time of the read, not its stored state: a row past its time reads as `Expired` before any write has ended it (its `endedAt` is then `null`), and a reservation that ran out reads as `ConsumeUnconfirmed`. `open` and `active` are the one status `Pending`, so a waiting flow does not tell whether a code was issued for it. `Pending` and `Reserved` are the flows that `inspect` shows as live. Under an eligibility-neutral policy an immediate success is an attempt like a wrong one: the flow stays `Pending`, or is `Exhausted` when it was the last, so `Consumed` does not count it. A status is a reading, not a last word: a later write can change what a row reports, as a consumer's late commit turns `ConsumeUnconfirmed` into `Consumed`, and `invalidateAllFor` turns into `Invalidated` an `Expired` or `ConsumeUnconfirmed` flow that no write had ended.

**Outside eligibility neutrality.** The search is for the operator and does not keep the neutrality that the service keeps towards the requester. `Reserved`, `Consumed` and `ConsumeUnconfirmed` are reached only by a flow whose right code was presented, so for a neutral purpose verified with `TransactionalConsume` they show that a code existed, as does the budget reset after a confirmed consumption. Never show the search, or anything derived from it, to the actor being verified or to an anonymous caller, and do not give it to an operator who must not learn which subjects have accounts.

**Guess budget.** `countedAttempts`, `failureBudget` and `budgetExhausted` are the values `verify` would act on at the time of the read, under the policy of the scope's actor type and purpose. `countedAttempts` is what is charged to the budget in the running window: the wrong attempts and, under an eligibility-neutral policy, a right code consumed immediately. `budgetWindowEndsAt` is when that window ends, `null` when none is running; while a budget reset waits for the next write, which restarts the window, it is as of the read. For a pair with no registered policy all four are `null`, and no budget filter matches it.

**What it covers and what it costs.** Only what is still on record: the purge and an erasure delete rows. No call writes, locks or charges anything, and none uses the read cache. The counts and the page are separate statements, so they share one snapshot only inside a transaction of yours that gives one. `total` counts every flow or scope on record in every call, and the schema has no index made for the search, so what a call costs grows with what the retention you give the purge keeps. Storage failures propagate as the driver's or the paginator's exception.

### Value types

- `ActorKeyFactory` (see [Default actor type](#default-actor-type)), `ActorType` (`[a-z][a-z0-9_]*`, at most 32 bytes), `VerificationPurpose` (same pattern, at most 64 bytes), `ActorKey` (type plus an id matching `[A-Za-z0-9._:-]{1,64}`), `FlowId` (positive integer). Comparison is byte-exact and case-sensitive; nothing is normalized silently. `ActorKey::canonical()` is the length-prefixed form `v1:<len(type)>:<type>:<len(id)>:<id>` that is unambiguous across actors.
- `VerificationPolicy` (immutable, validated on construction) and `VerificationPolicyRegistry` keyed by `(actor type, purpose)`; an unregistered pair fails closed, and a registry built with anything other than policies, or with two for one pair, is refused (`InvalidPolicyException`). Its settings, their defaults and their limits are in [Policy settings](#policy-settings).

### Policy settings

One `VerificationPolicy` holds the rules of one `(actor type, purpose)` pair. These are its constructor arguments, in order; times are in seconds.

| Argument | Default | Accepted | What it sets |
|---|---|---|---|
| `actorType`, `purpose` | required | an `ActorType`, a `VerificationPurpose` | The pair the policy applies to |
| `codeKind` | required | `CodeKindEnum::Otp` or `Token` | The kind of secret issued |
| `codeLength` | required | 4 to 10 for an OTP; 16 to 64 for a token | Decimal digits of an OTP, or random bytes of a token before encoding |
| `ttlSeconds` | required | 1 to 86400 (24 hours) | How long a flow and its code live, counted from the start of the flow |
| `maxAttempts` | required | 1 to 65535 | Attempts allowed on one flow; the upper bound is the range of the flow's 16-bit attempt columns |
| `verificationFailureBudget` | required | at least `maxAttempts` | Failures allowed per scope in one window, shared by all its flows; under an eligibility-neutral policy it counts attempts ([After a success](#the-core-engine)) |
| `failureBudgetWindowSeconds` | required | 1 to 86400 (24 hours) | The fixed window of that budget |
| `resendCooldownSchedule` | required | a non-empty list of positive waits that never decrease, none above 900 | The wait before the next flow, one value per ladder step; the last value repeats, and a single value is a fixed cooldown |
| `resendCooldownWindowSeconds` | required | at least the last wait | The window the ladder is counted over |
| `maxReleasesPerWindow` | `0` | 0 or more; only 0 when `eligibilityNeutral` is `true` | Released issuances left out of the ladder per window |
| `eligibilityNeutral` | `false` | `true` or `false` | Whether the purpose must not reveal that an account exists; `releaseIssuance` is then refused |
| `maxLiveFlows` | `1` | only 1 | Live flows allowed per scope |
| `issuanceLimits` | `[300 => 3, 3600 => 10, 86400 => 20]` | a non-empty map of positive windows to positive counts | Issuances the throttle allows per window: by default 3 in 5 minutes, 10 in an hour and 20 in 24 hours |

A value outside its range, or a combination that would cancel a protection, throws `InvalidPolicyException` when the policy is built; a live-flow limit other than 1 throws `UnsupportedPolicyException`. The limits are public constants of the class, such as `VerificationPolicy::MAX_TTL_SECONDS`. To turn the throttle off pass a `NullThrottle` to the factory; an empty `issuanceLimits` is refused.

**The strength of a valid policy is the consumer's choice.** There is deliberately no ceiling on the guess budget, the release allowance, an issuance limit, the cooldown window or an issuance window, so a consumer can pick values that make a protection practically inert, and the library does not second-guess them. The flow lifetime and the guess-budget window are the two durations with a ceiling, 24 hours each. The Redis throttle has narrower limits of its own (see *Limits* in [The optional Redis layer](#the-optional-redis-layer)). What the library owes is to enforce whatever valid policy it is given correctly: a window longer than the date range that the arithmetic and the `DATETIME(6)` columns can represent counts every recorded entry (it is clamped at the storable bound, never wrapped into the future), so the cooldown, the built-in throttle and the purge keep working at `PHP_INT_MAX` (proved in `ExtremePolicyValuesTest`).

### Results and enums

`StartedDTO`, `CooldownActiveDTO`, `AlreadyActiveDTO` (both may name the current flow), `IssuedDTO`, `IssuedCode`, `VerificationSuccessDTO`, `ConsumeReservation`, `FlowViewDTO` (a list of at most one `LiveFlowDTO` in this version), `LatestFlowDTO`, `InvalidationReportDTO`, `ErasureReportDTO`, `PurgeReportDTO`, and of the management search `FlowListItemDTO`, `ScopeListItemDTO` and `FlowStatusEnum`; `FlowStateEnum` (ten states, each listed in [Members](#members); their storage rules are in `schema/README.md`), `IssueModeEnum`, `ConsumeModeEnum`, `TransactionOwnershipEnum`, `CodeKindEnum`, `ReadConsistencyEnum`, `ErasureStatusEnum`.

`IssuedCode` and `ConsumeReservation` carry secrets: they are not `Stringable`, cannot be serialized, are redacted in `var_dump` and `print_r`, and are marked `#[SensitiveParameter]` wherever they are passed in. `var_export` and an `(array)` cast read raw properties and are not covered, so a secret must not be exported or logged. `FlowViewDTO` and `LatestFlowDTO` are eligibility-neutral by shape: they have no field about the existence of a code.

### Extension points

- `IssuanceThrottleInterface` (and the optional `ErasableIssuanceThrottleInterface`): `assertAllowed()` consumes an attempt, never refunds after commit, atomic, fails closed.
- `HashKeyProviderInterface`: `currentKeyVersion()` and `masterKey()` give versioned master keys of at least 32 bytes, generated by a secure random source or a secrets manager. The current version is 1 to 65535, the range of the stored `key_version`; any other is refused as `VerificationKeyUnavailableException::invalid()` (not retryable) before the code row is written. The flow may already be started and committed by then: `issue` starts it in its own transaction first, then releases it on a best-effort basis.
- `CacheInvalidationHandleInterface`: returned by `finalizeConsumption`; the consumer calls it after its own commit.
- `VerificationReadCacheInterface`: optional read acceleration for display only; never read for a decision; `put` must be an atomic compare-and-set on the actor generation. `Maatify\Verification\Adapter\Memory\InMemoryReadCache` is the shipped conformant implementation (one process only; its memory is bounded by what is live; each method reads the clock before it checks and changes its state, so a clock that yields, in a fiber or an event loop, cannot let an invalidation slip between the generation check and the write); `Maatify\Verification\Contract\Conformance\ReadCacheConformance` is the suite any adapter must pass.

### Exceptions

All extend the `maatify/exceptions` hierarchy and implement `VerificationExceptionInterface`, so category and HTTP status come from that hierarchy and the package adds no HTTP layer. No message, metadata or trace argument carries a raw code or key.

| Family | Exceptions |
|---|---|
| Format and policy | `ActorTypeRequiredException`, `InvalidIdentifierException`, `InvalidPolicyException`, `UnsupportedPolicyException`, `PolicyNotRegisteredException` |
| Verification outcome | `InvalidVerificationCodeException`, `VerificationCodeExpiredException`, `VerificationAttemptsExhaustedException`, `VerificationBudgetExhaustedException` (with `retryAfterSeconds`), `FlowIdRequiredException` (reserved) |
| Throttle | `VerificationRateLimitedException` (with `retryAfterSeconds`) |
| Flow state | `ConsumptionNotReservedException`, `ReservationSupersededException`, `ReservationExpiredException`, `FlowInvalidatedException`, `FlowExhaustedException`, `FlowAlreadyMaterializedException`, `ReleaseNotAllowedException` |
| Transactions | `ActiveTransactionException`, `NoActiveTransactionException` |
| Maintenance | `RetentionTooShortException` (the purge's retention is below `minimumRetentionSeconds()`; nothing was deleted) |
| Infrastructure | `VerificationInfrastructureException`: retryable only for a classified operational condition (a deadlock, a snapshot conflict, a lock wait timeout in a library-owned transaction, and a scope purged while it was being created); non-retryable (`permanent()`) for a backend reply the library does not accept, a failed Redis command or a corrupt cache entry. Its subclass `VerificationKeyUnavailableException`: retryable when the key store did not answer, not retryable (`::invalid()`) when the key or version is invalid as configured. A replacement throttle's exception is not part of this classification: it propagates as thrown |
| Misuse and defects | `InvalidValueException` (a constructor, configuration or value-object argument outside its contract), `UnsupportedOperationException` (serializing an issued code or a reservation), `CapabilityUnavailableException` (a Redis bridge without `ext-redis` or `predis/predis`), `VerificationInternalException` (a state that cannot occur under the scope lock, or a row, timestamp or reply the library did not write). None is retryable |

### Default actor type

The service entrypoint is explicit: the seven operations that start from an actor (`startFlow`, `issue`, `verify`, `inspect`, `latestFlow`, `invalidateAllFor`, `eraseActor`) take an `ActorKey`, and the five that start from something already issued take a `FlowId` (`materialize`, `prepareWithoutCode`), an `IssuedCode` (`releaseIssuance`) or a `ConsumeReservation` (`finalizeConsumption`, `releaseConsumption`), so the core always works with an explicit type and a stored row always carries its type. The optional default is applied by one pure resolver, `ActorKeyFactory::make($actorId, ?ActorType)`, which fails closed with `ActorTypeRequiredException` when no type and no default exist, and (when given the policy registry) refuses a default that no policy registers. It is not a second engine and reads or writes nothing. The default is safe only when all consumers share one id space. The library has no tenant dimension: if the same id can mean different actors in different tenants, put the tenant in `actor_id`. The fingerprint scheme is specified in [The core engine](#the-core-engine).

## Public API inventory

Everything below is the public contract. Anything not listed (the repositories under `Repository/Pdo/`, the row snapshots `*RowDTO` and `LedgerEntryDTO`, `ErasureScope`, `ReadCacheAccess`, `ReservationCacheHandle`, the management search's `ManagementQueryRepository`, `SqlConditions` and `CriteriaRules`, `Cooldown`, `GuessBudget`, `CodeGenerator`, `CodeFingerprinter`, and `ScopeVanishedException`, which reaches a consumer only as the cause of a retryable `VerificationInfrastructureException`) is `@internal`.

| Group | Types (namespace `Maatify\Verification\`) |
|---|---|
| Services | `Service\VerificationServiceInterface`, `Service\CoreVerificationService`, `Service\PurgeExpiredCodes` |
| Management search | `Management\Service\VerificationManagementQueryInterface`, `VerificationManagementQuery`; `Management\Criteria\FlowSearchCriteria`, `ScopeSearchCriteria`; `Management\DTO\FlowListItemDTO`, `ScopeListItemDTO`; `Management\Enum\FlowStatusEnum` |
| Creation | `Factory\VerificationFactory` (`fromPdo`, `purgeFromPdo`, `managementFromPdo`), `Factory\ActorKeyFactory` |
| Configuration | `Config\VerificationPolicy`, `Config\VerificationPolicyRegistry` |
| Value objects | `ValueObject\ActorKey`, `ActorType`, `VerificationPurpose`, `FlowId`, `ReadToken`, `IssuedCode`, `ConsumeReservation` |
| Results | `DTO\StartOutcomeInterface`, `DTO\IssueOutcomeInterface`, `StartedDTO`, `AlreadyActiveDTO`, `CooldownActiveDTO`, `IssuedDTO`, `VerificationSuccessDTO`, `FlowViewDTO`, `LiveFlowDTO`, `LatestFlowDTO`, `InvalidationReportDTO`, `ErasureReportDTO`, `PurgeReportDTO` |
| Enums | `Enum\FlowStateEnum`, `IssueModeEnum`, `ConsumeModeEnum`, `TransactionOwnershipEnum`, `CodeKindEnum`, `ReadConsistencyEnum`, `ErasureStatusEnum` |
| Extension points | `Contract\IssuanceThrottleInterface`, `ErasableIssuanceThrottleInterface`, `HashKeyProviderInterface`, `VerificationReadCacheInterface`, `CacheInvalidationHandleInterface`; conformance suites `Contract\Conformance\IssuanceThrottleConformance`, `ReadCacheConformance` |
| Shipped adapters | `Adapter\NullThrottle`, `Adapter\Pdo\TableBackedIssuanceThrottle`, `Adapter\Memory\InMemoryReadCache`, `Adapter\Redis\RedisReadCache`, `RedisIssuanceThrottle`, `ScriptClientInterface`, `Adapter\Redis\Client\PhpRedisScriptClient`, `PredisScriptClient` |
| Exceptions | `Exception\*` except the internal `ScopeVanishedException` (see [Exceptions](#exceptions)) |

### Members

Every public constant, enum case and method of those types, with its signature. `ReferenceMemberInventoryTest` compares this list with the code. Public properties are in [Entities and fields](#entities-and-fields) and [Policy settings](#policy-settings). A method that a class takes unchanged from one of these interfaces is listed under the interface. The constructors of `CoreVerificationService`, `PurgeExpiredCodes`, `VerificationManagementQuery` and `TableBackedIssuanceThrottle` take internal types and are not listed: `VerificationFactory` builds these classes. Exceptions also have the methods of the `maatify/exceptions` hierarchy.

```text
Adapter\Memory\InMemoryReadCache
    __construct(ClockInterface $clock)
    entryCount(): int   // entries held now, expired ones included; for diagnostics and tests
Adapter\Redis\Client\PhpRedisScriptClient
    const MAX_RETRIES = 100
    __construct(object $redis)
Adapter\Redis\Client\PredisScriptClient
    __construct(object $client)
Adapter\Redis\RedisIssuanceThrottle
    const MAX_WINDOW_SECONDS = 2678400
    const MAX_ALLOWED = 1000000
    __construct(ScriptClientInterface $client, VerificationPolicyRegistry $policies, string $prefix, array $history)
Adapter\Redis\RedisReadCache
    const MAX_ENTRY_SECONDS = 3600
    const KEY_SECONDS = 86400
    __construct(ScriptClientInterface $client, VerificationPolicyRegistry $policies, string $prefix, array $history)
Adapter\Redis\ScriptClientInterface
    eval(string $script, array $keys, array $arguments): array|string|int|null
Config\VerificationPolicy
    const MAX_TTL_SECONDS = 86400
    const MAX_COOLDOWN_SECONDS = 900
    const MAX_FAILURE_WINDOW_SECONDS = 86400
    const MIN_OTP_LENGTH = 4
    const MAX_OTP_LENGTH = 10
    const MIN_TOKEN_BYTES = 16
    const MAX_TOKEN_BYTES = 64
    const DEFAULT_ISSUANCE_LIMITS = [300 => 3, 3600 => 10, 86400 => 20]
    __construct(ActorType $actorType, VerificationPurpose $purpose, CodeKindEnum $codeKind, int $codeLength, int $ttlSeconds, int $maxAttempts, int $verificationFailureBudget, int $failureBudgetWindowSeconds, array $resendCooldownSchedule, int $resendCooldownWindowSeconds, int $maxReleasesPerWindow = 0, bool $eligibilityNeutral = false, int $maxLiveFlows = 1, array $issuanceLimits = [300 => 3, 3600 => 10, 86400 => 20])
    longestCooldownSeconds(): int   // the last step of the cooldown ladder
    cooldownFloorSeconds(): int   // the first step: the minimum gap between two flows of a scope
Config\VerificationPolicyRegistry
    __construct(array $policies)
    has(ActorType $actorType, VerificationPurpose $purpose): bool   // whether a policy is registered for the pair
    get(ActorType $actorType, VerificationPurpose $purpose): VerificationPolicy   // the policy of the pair; PolicyNotRegisteredException when there is none
    all(): array   // every policy, in registration order
Contract\CacheInvalidationHandleInterface
    invalidate(): void
Contract\Conformance\IssuanceThrottleConformance
    static failures(Closure $factory, ?Closure $passSeconds = null): array   // one line per broken rule; empty when the throttle conforms
Contract\Conformance\ReadCacheConformance
    static failures(Closure $factory, ?Closure $passSeconds = null): array   // one line per broken rule; empty when the cache conforms
Contract\ErasableIssuanceThrottleInterface
    eraseActor(ActorType $actorType, string $actorId): void   // removes what the throttle holds about the actor
Contract\HashKeyProviderInterface
    const MIN_KEY_BYTES = 32
    currentKeyVersion(): int   // the version that fingerprints new codes, 1 to 65535
    masterKey(int $keyVersion): string   // the key of a version returned earlier, at least MIN_KEY_BYTES bytes
Contract\IssuanceThrottleInterface
    assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void   // consumes one attempt or throws VerificationRateLimitedException; there is no read-only call
Contract\VerificationReadCacheInterface
    beginRead(ActorKey $actor): ReadToken
    get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO
    put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool
    invalidateActor(ActorKey $actor): void
DTO\AlreadyActiveDTO
    __construct(?FlowId $currentFlowId = null)
    jsonSerialize(): array
DTO\CooldownActiveDTO
    __construct(int $retryAfterSeconds, ?FlowId $currentFlowId = null)
    jsonSerialize(): array
DTO\ErasureReportDTO
    __construct(ErasureStatusEnum $database, ErasureStatusEnum $cache, ErasureStatusEnum $throttle)
    isComplete(): bool   // every component is Erased or NotApplicable
    jsonSerialize(): array
DTO\FlowViewDTO
    __construct(array $liveFlows, bool $exhausted, ?DateTimeImmutable $nextStartAllowedAt)
    isLive(): bool   // at least one live flow
    getIterator(): ArrayIterator   // iterates liveFlows only
    jsonSerialize(): array
DTO\InvalidationReportDTO
    __construct(int $flowsInvalidated, bool $cacheCleanupFailed = false)
    jsonSerialize(): array
DTO\IssuedDTO
    __construct(IssuedCode $code)
    jsonSerialize(): array
DTO\LatestFlowDTO
    __construct(FlowId $flowId, DateTimeImmutable $startedAt, DateTimeImmutable $expiresAt, int $flowAttemptsRemaining, bool $live)
    jsonSerialize(): array
DTO\LiveFlowDTO
    __construct(FlowId $flowId, DateTimeImmutable $expiresAt, int $flowAttemptsRemaining)
    jsonSerialize(): array
DTO\PurgeReportDTO
    __construct(int $flowsExpired, int $reservationsUnconfirmed, int $flowsDeleted, int $codesDeleted, int $scopesDeleted)
    jsonSerialize(): array
DTO\StartedDTO
    __construct(FlowId $flowId, DateTimeImmutable $expiresAt)
    jsonSerialize(): array
DTO\VerificationSuccessDTO
    __construct(FlowId $flowId, ?ConsumeReservation $reservation = null)
    isReserved(): bool   // consumption is pending: finalize or release it
    jsonSerialize(): array
Enum\CodeKindEnum
    case Otp = 'otp'
    case Token = 'token'
Enum\ConsumeModeEnum
    case ImmediateConsume = 'immediate_consume'
    case TransactionalConsume = 'transactional_consume'
Enum\ErasureStatusEnum
    case Erased = 'erased'   // the actor's data was removed
    case NotApplicable = 'not_applicable'   // the component is not in use
    case NotErasable = 'not_erasable'   // it holds data about the actor and cannot erase it
    case Failed = 'failed'   // the data may remain; the operation can be retried
    isClear(): bool   // Erased or NotApplicable
Enum\FlowStateEnum
    case Open = 'open'   // live; no code is accepted for it
    case Active = 'active'   // live; verify can accept its code
    case Consuming = 'consuming'   // live; reserved by TransactionalConsume
    case Consumed = 'consumed'   // ended by a verified code
    case Expired = 'expired'   // its lifetime passed
    case Exhausted = 'exhausted'   // it used all its attempts
    case Superseded = 'superseded'   // a newer flow replaced it
    case Invalidated = 'invalidated'   // ended by invalidateAllFor
    case Released = 'released'   // its issuance was released, or issue could not issue its code
    case ConsumeUnconfirmed = 'consume_unconfirmed'   // its reservation ran out; never restored
    isLive(): bool   // Open, Active or Consuming
    isTerminal(): bool   // every other state
    holdsActiveSlot(): bool   // the same as isLive()
Enum\IssueModeEnum
    case ReplaceActive = 'replace_active'
    case OnlyIfNoActive = 'only_if_no_active'
Enum\ReadConsistencyEnum
    case Fresh = 'fresh'
    case Cached = 'cached'
Enum\TransactionOwnershipEnum
    case Library = 'library'
    case Consumer = 'consumer'
Exception\VerificationInfrastructureException
    static permanent(string $message, ?Throwable $previous = null): VerificationInfrastructureException   // a failure a rerun cannot be expected to fix: not retryable
Exception\VerificationKeyUnavailableException
    static invalid(string $message, ?Throwable $previous = null): VerificationKeyUnavailableException   // a key or version that is wrong as configured: not retryable
Exception\VerificationRateLimitedException
    __construct(int $retryAfterSeconds, string $message = 'Too many verification attempts.', ?Throwable $previous = null)
Factory\ActorKeyFactory
    __construct(?ActorType $defaultActorType = null, ?VerificationPolicyRegistry $registry = null)
    make(string $actorId, ?ActorType $actorType = null): ActorKey   // ActorTypeRequiredException when there is no type and no default
Factory\VerificationFactory
    static fromPdo(PDO $pdo, VerificationPolicyRegistry $policies, HashKeyProviderInterface $keys, ClockInterface $clock, ?IssuanceThrottleInterface $throttle = null, ?LoggerInterface $logger = null, int $maxDeadlockRetries = 2, ?VerificationReadCacheInterface $cache = null, int $consumeReservationSeconds = 30, int $readCacheTtlSeconds = 30): CoreVerificationService
    static purgeFromPdo(PDO $pdo, VerificationPolicyRegistry $policies, ClockInterface $clock, ?LoggerInterface $logger = null, int $batchSize = 200, int $maxBatches = 50, int $maxDeadlockRetries = 2): PurgeExpiredCodes
    static managementFromPdo(PDO $pdo, VerificationPolicyRegistry $policies, ClockInterface $clock): VerificationManagementQuery
Management\Criteria\FlowSearchCriteria
    __construct(PageRequest $pageRequest = new PageRequest(), ?ActorType $actorType = null, ?string $actorId = null, ?string $actorIdPrefix = null, ?VerificationPurpose $purpose = null, ?FlowId $flowId = null, ?array $statuses = null, ?DateTimeImmutable $createdFrom = null, ?DateTimeImmutable $createdUntil = null, ?DateTimeImmutable $expiresFrom = null, ?DateTimeImmutable $expiresUntil = null, ?DateTimeImmutable $endedFrom = null, ?DateTimeImmutable $endedUntil = null, ?int $minAttemptsUsed = null, ?int $maxAttemptsUsed = null)
Management\Criteria\ScopeSearchCriteria
    __construct(PageRequest $pageRequest = new PageRequest(), ?ActorType $actorType = null, ?string $actorId = null, ?string $actorIdPrefix = null, ?VerificationPurpose $purpose = null, ?DateTimeImmutable $createdFrom = null, ?DateTimeImmutable $createdUntil = null, ?bool $hasLiveFlow = null, ?bool $budgetExhausted = null, ?int $minCountedAttempts = null, ?int $maxCountedAttempts = null)
Management\DTO\FlowListItemDTO
    __construct(FlowId $flowId, ActorKey $actor, VerificationPurpose $purpose, FlowStatusEnum $status, DateTimeImmutable $startedAt, DateTimeImmutable $expiresAt, ?DateTimeImmutable $endedAt, int $flowAttemptsUsed, int $maxAttempts)
    jsonSerialize(): array
Management\DTO\ScopeListItemDTO
    __construct(ActorKey $actor, VerificationPurpose $purpose, DateTimeImmutable $createdAt, ?FlowId $latestFlowId, bool $hasLiveFlow, ?int $countedAttempts, ?int $failureBudget, ?bool $budgetExhausted, ?DateTimeImmutable $budgetWindowEndsAt)
    jsonSerialize(): array
Management\Enum\FlowStatusEnum
    case Pending = 'pending'
    case Reserved = 'reserved'
    case Consumed = 'consumed'
    case Expired = 'expired'
    case Exhausted = 'exhausted'
    case Superseded = 'superseded'
    case Invalidated = 'invalidated'
    case Released = 'released'
    case ConsumeUnconfirmed = 'consume_unconfirmed'
Management\Service\VerificationManagementQueryInterface
    searchFlows(FlowSearchCriteria $criteria): PageResultDTO
    searchScopes(ScopeSearchCriteria $criteria): PageResultDTO
Service\CoreVerificationService
    const MAX_RESERVATION_SECONDS = 3600
    const MAX_READ_CACHE_TTL_SECONDS = 300
Service\PurgeExpiredCodes
    minimumRetentionSeconds(): int   // the shortest retention the registered policies allow
    run(int $retentionSeconds): PurgeReportDTO   // ends expired flows, then deletes records older than the retention
Service\VerificationServiceInterface
    startFlow(ActorKey $actor, VerificationPurpose $purpose, IssueModeEnum $mode = IssueModeEnum::ReplaceActive, TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library): StartOutcomeInterface
    materialize(FlowId $flowId): IssuedCode
    prepareWithoutCode(FlowId $flowId): void
    issue(ActorKey $actor, VerificationPurpose $purpose, IssueModeEnum $mode = IssueModeEnum::ReplaceActive): IssueOutcomeInterface
    verify(ActorKey $actor, VerificationPurpose $purpose, string $code, ?FlowId $flowId = null, ConsumeModeEnum $mode = ConsumeModeEnum::ImmediateConsume): VerificationSuccessDTO
    finalizeConsumption(ConsumeReservation $reservation): CacheInvalidationHandleInterface
    releaseConsumption(ConsumeReservation $reservation): bool
    inspect(ActorKey $actor, VerificationPurpose $purpose, ReadConsistencyEnum $consistency = ReadConsistencyEnum::Fresh): FlowViewDTO
    latestFlow(ActorKey $actor, VerificationPurpose $purpose): ?LatestFlowDTO
    releaseIssuance(IssuedCode $issued, TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library): bool
    invalidateAllFor(ActorKey $actor, ?VerificationPurpose $purpose = null, TransactionOwnershipEnum $ownership = TransactionOwnershipEnum::Library): InvalidationReportDTO
    eraseActor(ActorKey $actor): ErasureReportDTO
ValueObject\ActorKey
    const MAX_ID_LENGTH = 64
    __construct(ActorType $type, string $id)
    equals(ActorKey $other): bool
    canonical(): string   // v1:<len(type)>:<type>:<len(id)>:<id>
ValueObject\ActorType
    const MAX_LENGTH = 32
    __construct(string $value)
    equals(ActorType $other): bool
ValueObject\ConsumeReservation
    __construct(FlowId $flowId, string $token, DateTimeImmutable $consumeUntil)
    token(): string   // the reservation's secret
    jsonSerialize(): array
ValueObject\FlowId
    __construct(int $value)
    equals(FlowId $other): bool
ValueObject\IssuedCode
    __construct(FlowId $flowId, string $code, CodeKindEnum $kind, DateTimeImmutable $expiresAt, string $fingerprint)
    reveal(): string   // the raw code, for delivery; the same value on every call
    fingerprint(): string   // identifies the issuance for releaseIssuance
    jsonSerialize(): array
ValueObject\ReadToken
    __construct(ActorKey $actor, string $generation)
ValueObject\VerificationPurpose
    const MAX_LENGTH = 64
    __construct(string $value)
    equals(VerificationPurpose $other): bool
```

## Workflow

The usual sequence, with the runnable file for each variant in [`examples/`](examples/):

1. `VerificationFactory::fromPdo(...)` once, with your policies, keys and clock ([`bootstrap.php`](examples/bootstrap.php)).
2. `issue(actor, purpose)` returns `IssuedDTO`, `CooldownActiveDTO` or `AlreadyActiveDTO`; you deliver `IssuedDTO->code->reveal()` yourself ([`01-issue-and-verify.php`](examples/01-issue-and-verify.php), as a token in a link: [`07-token-link.php`](examples/07-token-link.php)), and call `releaseIssuance` when the delivery is confirmed to have failed ([`06-release-and-purge.php`](examples/06-release-and-purge.php)). For a flow that must not reveal whether an account exists, `startFlow`, then `materialize` for the flow you send a code for and `prepareWithoutCode` for the one you do not ([`02-eligibility-neutral-reset.php`](examples/02-eligibility-neutral-reset.php)).
3. `verify(actor, purpose, code)` returns `VerificationSuccessDTO` or throws; with `TransactionalConsume` it reserves the flow, you `finalizeConsumption` inside your own transaction, and release on rollback ([`03-transactional-consume.php`](examples/03-transactional-consume.php)).
4. `inspect` shows the neutral state, optionally cached ([`04-read-cache.php`](examples/04-read-cache.php), Redis: [`05-redis-layer.php`](examples/05-redis-layer.php)); `latestFlow` reports the newest flow after it has ended too ([`01-issue-and-verify.php`](examples/01-issue-and-verify.php)).
5. For your administration screens, `managementFromPdo(...)` then `searchFlows` and `searchScopes` ([`08-management-search.php`](examples/08-management-search.php)).
6. `invalidateAllFor` ([`04-read-cache.php`](examples/04-read-cache.php)), `eraseActor` ([`01-issue-and-verify.php`](examples/01-issue-and-verify.php)), and a scheduled `PurgeExpiredCodes::run` ([`06-release-and-purge.php`](examples/06-release-and-purge.php)) maintain the state.

## Entities and fields

Field categories: **public** (safe to return and to encode as JSON), **secret** (never leaves the object: not in JSON, `var_dump`, `print_r`, logs or serialization), **internal** (storage snapshot, not public API). Identifier ranges: an actor type matches `[a-z][a-z0-9_]*` (at most 32 bytes), a purpose the same (at most 64 bytes), an actor id `[A-Za-z0-9._:-]{1,64}`, a flow id is a positive integer.

| Type | Field | Type | Category |
|---|---|---|---|
| `ActorKey` | `type`, `id` | `ActorType`, `string` | public |
| `ActorType`, `VerificationPurpose` | `value` | `string` | public |
| `FlowId` | `value` | `int` | public |
| `ReadToken` | `actor`, `generation` | `ActorKey`, `string` (opaque) | public to the cache implementation only |
| `StartedDTO` | `flowId`, `expiresAt` | `FlowId`, `DateTimeImmutable` | public |
| `AlreadyActiveDTO` | `currentFlowId` | `?FlowId` | public |
| `CooldownActiveDTO` | `retryAfterSeconds`, `currentFlowId` | `int`, `?FlowId` | public |
| `IssuedDTO` | `code` | `IssuedCode` | public (holds a secret; JSON shows only its public fields) |
| `IssuedCode` | `flowId`, `kind`, `expiresAt` | `FlowId`, `CodeKindEnum`, `DateTimeImmutable` | public |
| `IssuedCode` | raw code, fingerprint | `string` | **secret** (the code is delivered at issuance. Repeated calls to `reveal()` on the same object return the same code) |
| `VerificationSuccessDTO` | `flowId`, `reservation` | `FlowId`, `?ConsumeReservation` | public |
| `ConsumeReservation` | `flowId`, `consumeUntil` | `FlowId`, `DateTimeImmutable` | public |
| `ConsumeReservation` | reservation token | `string` | **secret** |
| `FlowViewDTO` | `liveFlows`, `exhausted`, `nextStartAllowedAt` | `list<LiveFlowDTO>`, `bool`, `?DateTimeImmutable` | public |
| `LiveFlowDTO` | `flowId`, `expiresAt`, `flowAttemptsRemaining` | `FlowId`, `DateTimeImmutable`, `int` | public |
| `LatestFlowDTO` | `flowId`, `startedAt`, `expiresAt`, `flowAttemptsRemaining`, `live`, `exhausted` | `FlowId`, `DateTimeImmutable`, `DateTimeImmutable`, `int`, `bool`, `bool` | public |
| `InvalidationReportDTO` | `flowsInvalidated`, `cacheCleanupFailed` | `int`, `bool` | public |
| `ErasureReportDTO` | `database`, `cache`, `throttle` | `ErasureStatusEnum` | public |
| `PurgeReportDTO` | `flowsExpired`, `reservationsUnconfirmed`, `flowsDeleted`, `codesDeleted`, `scopesDeleted` | `int` | public |
| `FlowSearchCriteria` | `pageRequest`, `actorType`, `actorId`, `actorIdPrefix`, `purpose`, `flowId`, `statuses` | `PageRequest`, `?ActorType`, `?string`, `?string`, `?VerificationPurpose`, `?FlowId`, `?list<FlowStatusEnum>` | public (input) |
| `FlowSearchCriteria` | `createdFrom`, `createdUntil`, `expiresFrom`, `expiresUntil`, `endedFrom`, `endedUntil`, `minAttemptsUsed`, `maxAttemptsUsed` | `?DateTimeImmutable` (six), `?int`, `?int` | public (input) |
| `ScopeSearchCriteria` | `pageRequest`, `actorType`, `actorId`, `actorIdPrefix`, `purpose`, `createdFrom`, `createdUntil`, `hasLiveFlow`, `budgetExhausted`, `minCountedAttempts`, `maxCountedAttempts` | `PageRequest`, `?ActorType`, `?string`, `?string`, `?VerificationPurpose`, `?DateTimeImmutable`, `?DateTimeImmutable`, `?bool`, `?bool`, `?int`, `?int` | public (input) |
| `FlowListItemDTO` | `flowId`, `actor`, `purpose`, `status`, `startedAt`, `expiresAt`, `endedAt`, `flowAttemptsUsed`, `maxAttempts`, `flowAttemptsRemaining` | `FlowId`, `ActorKey`, `VerificationPurpose`, `FlowStatusEnum`, `DateTimeImmutable`, `DateTimeImmutable`, `?DateTimeImmutable`, `int`, `int`, `int` | public (names an actor: operator only) |
| `ScopeListItemDTO` | `actor`, `purpose`, `createdAt`, `latestFlowId`, `hasLiveFlow`, `countedAttempts`, `failureBudget`, `budgetExhausted`, `budgetWindowEndsAt` | `ActorKey`, `VerificationPurpose`, `DateTimeImmutable`, `?FlowId`, `bool`, `?int`, `?int`, `?bool`, `?DateTimeImmutable` | public (names an actor: operator only) |
| `FlowRowDTO`, `CodeRowDTO`, `ScopeRowDTO`, `LedgerEntryDTO` | storage columns | see [`schema/README.md`](schema/README.md) | internal; the JSON of each omits the reservation token, the fingerprint and the actor id |

### Stored fields by role

The columns of the three tables, by what may change them. No operation changes a stable identity column, and there is no generic update: every write is a statement of the library for one transition. There is no soft delete; a row leaves only through the purge or an erasure. The meaning of each column is in [`schema/README.md`](schema/README.md).

| Entity | Stable identity | Fixed at creation | Mutable business | Lifecycle | Ordering |
|---|---|---|---|---|---|
| Scope (`verification_scopes`) | `id`; `actor_type`, `actor_id`, `purpose` (unique together) | `created_at` | `failure_total`, `failure_base`, `failure_window_started_at` (the guess budget) | none: a scope has no state | `latest_flow_id` points at the newest flow |
| Flow (`verification_issuance_ledger`) | `id`, `scope_id` | `created_at`, `expires_at`, `max_attempts` | `flow_attempts`, `budget_mark` | `state`, `active_slot`, `ended_at`, `code_id`, `consume_token`, `consume_until` | `id`: a smaller id in a scope is an older flow |
| Code (`verification_codes`) | `id`, `flow_id` (unique) | `fingerprint`, `kind`, `key_version`, `created_at`, `expires_at` | none | none: its flow carries the state | none: at most one row per flow |

## Source layout and construction

**Source Topology: Single Capability.** The package is one capability, so `src/` is `src/{Responsibility}/`, and the operator side is `src/Management/{Responsibility}/`, with the technology as a sub-folder only inside the responsibility that needs it (Package Building Standard §5):

| Folder | Holds |
|---|---|
| `Service/` | `VerificationServiceInterface`, `CoreVerificationService`, `PurgeExpiredCodes`, and the engine's pure parts (`Cooldown`, `GuessBudget`, `CodeFingerprinter`, `CodeGenerator`, `ReadCacheAccess`, `ReservationCacheHandle`) |
| `Repository/Pdo/` | The internal PDO repositories and their helpers (`FlowRepository`, `ScopeRepository`, `CodeRepository`, `Column`, `Connection`, `Tables`, `Timestamp`, `TransientFailure`) |
| `Adapter/` | `NullThrottle`; `Adapter/Pdo/` the table-backed throttle; `Adapter/Memory/` the in-memory read cache; `Adapter/Redis/` and `Adapter/Redis/Client/` the optional Redis layer and its two bridges |
| `Contract/` | The extension-point interfaces and `Contract/Conformance/` (the shipped conformance suites) |
| `Config/` | `VerificationPolicy`, `VerificationPolicyRegistry` |
| `Management/` | The operator side, split by responsibility inside the capability: `Criteria/` (the search inputs), `DTO/` (the listed items), `Enum/`, `Repository/Pdo/` (the internal search SQL), `Service/` |
| `DTO/` | Results and reports (`*DTO`, `final readonly`, `JsonSerializable`), the two outcome interfaces, and the internal row snapshots (`FlowRowDTO`, `CodeRowDTO`, `ScopeRowDTO`, `LedgerEntryDTO`) |
| `ValueObject/` | `ActorKey`, `ActorType`, `FlowId`, `VerificationPurpose`, `ReadToken`, and the secret holders `IssuedCode`, `ConsumeReservation` |
| `Factory/` | `VerificationFactory`, `ActorKeyFactory` |
| `Enum/`, `Exception/` | `*Enum` and the exception family |

Interfaces end in `Interface`, enums in `Enum`, DTOs in `DTO`, exceptions in `Exception`; the file name is the type name. `SourceStructureTest` enforces the layout.

**Creating the services.** `CoreVerificationService` and `PurgeExpiredCodes` receive already-built collaborators and only orchestrate; they never build a repository. `VerificationFactory::fromPdo()`, `VerificationFactory::purgeFromPdo()` and `VerificationFactory::managementFromPdo()` build them on **one** PDO connection (the repositories, the transaction runner and the default throttle share it), so the transaction the library opens, or the consumer's open one, covers every statement.

**JSON.** Every DTO is `JsonSerializable` and encodes its public data; a fixture pins the shape of each. `IssuedCode` and `ConsumeReservation` cannot be serialized by PHP (`serialize` throws) and hide their secrets: their JSON, and the JSON of the results that hold them, has only `flowId`, `kind`, `expiresAt` and `flowId`, `consumeUntil`. The internal row snapshots omit the reservation token and the code fingerprint. `FlowViewDTO` iterates its live flows.

**Operational Read/Reporting: In Scope** (Package Building Standard §15). The package owns persisted verification state (scopes, flows, codes), so reading it is part of the capability. For one actor, `inspect()` returns the eligibility-neutral live view, `latestFlow()` the newest flow after it has ended too, and `invalidateAllFor`, `eraseActor` and the purge each return a report (`InvalidationReportDTO`, `ErasureReportDTO`, `PurgeReportDTO`). Across actors, the [management search](#management-search) lists, filters and counts flows and scopes. `latestFlow` exists because `inspect` cannot tell a flow that ran out of attempts from one that was consumed. Deliberately not reported: the code, its fingerprint and key version, the reservation proof, and, except for what the management search shows once a right code was presented (it is [outside eligibility neutrality](#management-search)), whether a code exists for a flow. Not supported: filtering by several actor types or purposes at once or by when a budget window started, history past what the purge keeps, reasons of failed attempts (the library records counts, not events), delivery outcomes (delivery is the Host's), and grouped or time-series aggregates.

## The core engine

`Maatify\Verification\Service\CoreVerificationService` (public) implements the operations of `VerificationServiceInterface`; this section covers the eight core ones in `ImmediateConsume`, the others have their own sections. Create it with `VerificationFactory::fromPdo()`: `PDO` (exception error mode), `VerificationPolicyRegistry`, `HashKeyProviderInterface`, `ClockInterface`, optional `IssuanceThrottleInterface` (default: the built-in table-backed one), optional PSR-3 logger, `maxDeadlockRetries` (0 to 3, default 2; any other value makes `fromPdo()` and `purgeFromPdo()` throw the persistence package's `InvalidTransactionConfigurationException`, unwrapped), the optional read cache, `consumeReservationSeconds` (1 to 3600, default 30) and `readCacheTtlSeconds`. The factory builds every collaborator on that one connection; the service itself receives them already built.

- **One lock point.** `startFlow`, `issue`, `verify`, `materialize`, `prepareWithoutCode`, `releaseIssuance`, `invalidateAllFor`, `eraseActor` and the purge's first phase take the scope row's lock first (`startFlow` and `verify` create the row when absent; the others lock the existing one), then read flows and codes; one scope is therefore serialized across them. The purge's deletion of ended flows and their codes takes no scope lock, and its deletion of idle scopes starts by locking the eligible scope rows themselves (see the purge below). Four operations deliberately do not: `inspect` and `latestFlow` only read and never write or create a scope; `finalizeConsumption` is one conditional statement on the flow's row inside the consumer's transaction; and `releaseConsumption` locks only that flow's row, with `SKIP LOCKED`. A flow's ledger row is read under that lock. An operation that starts from a flow id (`materialize`, `prepareWithoutCode`, `releaseIssuance`) reads the flow without a lock, locks its scope, and reads it again under the lock; `verify` with a flow id locks the actor's scope first and takes the flow's lock only when the flow belongs to that scope.
- **One order for a scope's two locks.** A scope is locked through its unique key (actor type, actor id, purpose) and its row, the key first. Every operation you can run in your own transaction (`startFlow`, `releaseIssuance`, `invalidateAllFor`) keeps that order, so ending a flow and starting another for the same scope in one transaction does not deadlock with a request for it (proved by `LockOrderTest`). Operations that only the library's transactions run may lock the row alone, or try the key without waiting for it. In `Consumer` ownership both locks stay until you commit: a request for the same scope waits, and so does the first request of another actor whose new key falls right before this one, because the server locks that gap with the key. Replacing a live flow holds back no other scope that already exists, and neither the purge nor an erasure of another actor (proved by `LockOrderTest` and `BatchLockTest`). To start flows for several purposes of one actor in one transaction, start them in ascending order of purpose: in another order, the first flow a purpose ever has can deadlock with a request for the purpose you started before it. Keep that transaction short, and lock several scopes in one fixed order.
- **Refusals keep their effect.** A transaction callback returns its verdict; refusals that must persist (a charged failure, an ended flow) are thrown only after the commit. Anything else that escapes a callback rolls everything back, charges nothing and returns no raw code. What the caller sees follows the classification rule: a deadlock, a snapshot conflict, or a lock wait timeout in a library-owned transaction (nothing is half-done), is a retryable `VerificationInfrastructureException` with the cause chained. In `Consumer` ownership a lock wait timeout is **not** classified: by default the server rolls back only the statement that timed out, so the consumer's transaction stays open with its earlier changes; it reaches the consumer as the original `PDOException` (driver code 1205) and the consumer rolls its own transaction back (proved by `ErrorSemanticsTest`); a library exception (a missing key is `VerificationKeyUnavailableException`) and every other failure the library cannot classify (a `PDOException` of another kind, such as a lost connection whose commit outcome is unknown; a shared dependency's own exception, such as the transaction runner's; an `Error`) reach the caller unchanged, with the original as the exception. A blind catch-all conversion is not used anywhere (PACKAGE_BUILDING_STANDARD section 7), and a guard test lists every `catch (Throwable)` in `src`.
- **Snapshot conflicts** (driver code 1020) happen only with `innodb_snapshot_isolation` on, which is off by default on MariaDB 11.4: the server refuses to lock a row that another session changed after the transaction's snapshot was opened, and rolls the whole transaction back. The library runs a transaction of its own again, up to three runs in all and whatever `maxDeadlockRetries` is, and reports the conflict only when every run met one. In `Consumer` ownership nothing can be run again: your earlier work in that transaction is gone too, so roll back and start a new one. A plain read you make before calling the library in your transaction opens the snapshot early and makes a conflict more likely (proved by `SnapshotConflictTest`, on 11.4 with the setting on). With the setting off, `invalidateAllFor` in your transaction still ends a flow that another session committed after that read, but it does not find a scope created after it: call it before you read anything.
- **Time** is read from the injected clock once per operation, and the built-in throttle receives that instant. The exceptions: `issue` is two operations, `startFlow` then `materialize`, each with its own read, and releasing the flow of a failed second one reads it again; `invalidateAllFor` reads it once per scope; a `Cached` `inspect` reads it for the lookup and again when the database has to answer; and a transaction replayed after a deadlock or a snapshot conflict reads it anew. Instants are stored as UTC `DATETIME(6)`. The clock is the engine's only source of time.
- **Codes.** An OTP is `codeLength` decimal digits drawn with `random_int` (leading zeros kept); a token is `codeLength` random bytes from `random_bytes`, as unpadded base64url. No fallback source exists.
- **Fingerprint.** `HMAC-SHA-256` over a frame of length-prefixed fields (4-byte big-endian length each): the tag `maatify/php-verification/hmac/v1`, actor type, actor id, purpose, flow id, kind, key version, code. The key is `HKDF-SHA-256(master, 32, frame(tag, kind, key version))`. Masters under 32 bytes or unavailable keys raise `VerificationKeyUnavailableException` (no key material, no cause attached). Each stored fingerprint carries its key version, so an old version keeps verifying while its master key is available. A fingerprint binds the flow; whether an old flow accepts a code is decided by its state, never by the fingerprint.
- **Start.** Expired live flows are ended `expired`; the cooldown is checked, then the built-in throttle (inside the transaction), then the mode: `ReplaceActive` supersedes the oldest live flow, `OnlyIfNoActive` returns `AlreadyActiveDTO`. A replacement throttle is called once before the transaction and its attempt is not refunded. With `Consumer` ownership the flow joins the consumer's transaction: the library neither begins nor commits. If another session committed a flow for the same scope after your transaction's first read, that flow is not replaced: unless the cooldown already refuses the start, the answer is `AlreadyActiveDTO` with its id, in both modes; with `innodb_snapshot_isolation` on, the server reports a conflict instead (a retryable `VerificationInfrastructureException`).
- **Issue.** `issue` is `startFlow` then `materialize`, two transactions. If the second fails before its commit, the engine tries to end the flow `released`, only while it is still `open` and not prepared by another caller: a raw code is returned only after its transaction commits and that same transaction makes the flow `active`, so an `open` flow never had a code issued. If the commit itself fails, the engine releases nothing and logs a warning, because a failed commit is no evidence that the connection can be used again: the flow is `active` with its code if the commit went through, or `open` without one until it expires or a new start replaces it, and either counts toward the ladder and the floor while it is inside the cooldown window. Whether to go on using that connection is your decision. A flow the engine did end `released` always counts toward the floor, and toward the ladder only beyond the `maxReleasesPerWindow` allowance (see Cooldown).
- **Cooldown.** From the ledger entries inside the cooldown window: each entry is one ladder step, except that the oldest `maxReleasesPerWindow` entries in state `released` are not counted; with `n` counted steps the next start waits `schedule[min(n, steps) - 1]` seconds after the last counted step; the floor (first schedule value after the most recent entry of any state) always holds. Which released entries are free is chosen oldest first. `nextStartAllowedAt` of `inspect` is the end of this wait, or `null` when it holds nothing back now. It speaks for the cooldown only: a start can still be refused by the issuance throttle, or answered `AlreadyActiveDTO` for a live flow.
- **Throttle.** `NullThrottle` disables only this layer: the cooldown ladder, the floor and the guess budget stay active. The built-in throttle counts the actor's flows in every state for each `window => allowed` pair of the policy and refuses with the exact wait; it is the only throttle evaluated inside the transaction.
- **Prepare without a code.** `prepareWithoutCode` is the other second stage, for a flow you will not send a code for. It does what `materialize` does (scope lock, checks, key requests, one inserted row, one update, the same number of statements and the same refusals) and issues nothing: the flow stays `open` until it ends like any other. You choose the command; the library is not told why and stores no reason.
  - *It never accepts a code.* Only the stored code of an `active` flow is accepted, reserved, consumed or resets the budget. Whatever the comparison says, a flow prepared without a code gives the ordinary refusal and is charged for it. This rests on the flow's state, not on the random value stored for the comparison.
  - *Once per flow.* A flow is prepared at most once, no code can be issued for it later, and an earlier code is never returned again. While the prepared flow is live, and after its code was used or its issuance released, both commands refuse it with `FlowAlreadyMaterializedException`, without saying which one ran. Once it has ended otherwise or its record is gone, the lifecycle refusal comes first: `ReservationSupersededException`, `FlowInvalidatedException`, `FlowExhaustedException`, or `ReservationExpiredException` (recorded as expired, or deleted). When the answer to the commit was lost, the two commands differ. After `materialize` the issuance is treated as having happened: the code cannot be recovered, the call is not to be repeated automatically for that flow, and another code needs a new flow. `prepareWithoutCode` has no code to lose and can be repeated under the same rules: it prepares the flow if that is still possible, or gives one of these refusals.
  - *What stays yours.* The library makes the preparation comparable, not your request. What you do around the call (deciding, queueing, delivering, answering) is yours to keep neutral. Someone who reads the tables directly can tell the two apart, and so can a user of the [management search](#management-search) once a right code was reserved.
- **Guess budget.** `failure_total` and `failure_base` on the scope row; the count is their difference, and zero once its fixed window has ended. A window starts when a charge is recorded at count zero; a success resets the budget (`failure_base = failure_total`, no window), except an immediate one under an eligibility-neutral policy, which is charged like any attempt (below); a refusal because of the budget charges nothing and compares nothing.
- **Verify.** How failures are charged: no live flow, expired flow (ended `expired`), exhausted attempts, wrong code, a flow without a code yet (charged like a wrong code), a reserved flow (neutral refusal) are all charged to the shared budget, and only a wrong code for a live (`open` or `active`) flow also costs that flow an attempt; a budget already exhausted refuses before any comparison and charges nothing more; the flow ends `exhausted` when its attempts reach their limit; a missing key rolls back without charging. A prepared flow, with a code or without one, is compared under the key version stored when it was prepared, so after a rotation both need that version and both report its absence as a key fault. When nothing is stored to compare, one fingerprint and one constant-time comparison are still performed.
- **After a success under an eligibility-neutral policy** (`ImmediateConsume` only). The success ends the code, not the flow. It counts once as an attempt of the flow; the flow stays live, counts every further attempt and ends by its limit (also when the success was the last attempt), its expiry, a replacement or an invalidation, like a flow prepared without a code. The used code is never accepted, reserved, prepared or released again.
  - *What the reads mean.* `inspect`, `latestFlow` and `currentFlowId` follow their ordinary rules, so they show such a flow as live with its attempts. `live` says that the flow still counts attempts, never that a code would be accepted; the only proof of a success is the result of `verify`.
  - *The budget counts attempts.* The success takes one unit of the scope's budget, as a wrong attempt does. It resets nothing and does not restart a running window; as the first charged attempt it starts one. It succeeds on the last unit too, and the next `verify` is then refused until the window ends, also on a replacement flow. It is not reported as a failed verification: `failure_total` counts charged attempts here, not failures only. The price is that a caller who succeeded after many wrong attempts keeps the count they used until the window ends, so choose `verificationFailureBudget` for the honest use of one window.
  - *What it does not cover.* `TransactionalConsume` works the same under every policy: the reservation costs no attempt and no unit, and its finalization ends the flow `consumed` and resets the budget.
- **Release.** `releaseIssuance` ends the live `active` flow as `released` only for a genuine issuance: the issuance's fingerprint must equal the stored one and its raw code must re-derive that fingerprint with the stored kind and key version (the fingerprint alone is not a capability, and nothing the caller states about kind or key version is authority); it returns `false` for anything else (consumed, replaced, expired, forged fingerprint or code). Two cases throw instead, and release nothing: an eligibility-neutral policy refuses the call with `ReleaseNotAllowedException`, and a key the provider cannot supply is a `VerificationKeyUnavailableException`.
- **Inspect.** A read of the live flows (expiry judged on the clock), whether the budget is exhausted and when a new flow may start; it never writes and never creates a scope. `Cached` is served from the optional read cache when one is configured ([The optional read cache](#the-optional-read-cache)) and from the database otherwise. Its `exhausted` is the scope's guess budget, not a flow's attempts.
- **Latest flow.** `latestFlow` reads the newest flow of the scope, ended or not: its id, start, expiry, attempts remaining, `live` (the rule of `inspect`: not past its expiry, and a reservation counts while it lasts) and `exhausted` (this flow used all of its own attempts). A flow that was consumed, expired, replaced, invalidated or released with attempts left is neither live nor exhausted, and the result does not say which happened, nor anything about a code or a reservation. It is a state to show or to bind a protection key to, never a permission: only `verify` accepts a code, and the read charges nothing.
  - *Consistency.* It always reads the database, never the read cache, in one statement that takes no lock, so a flow replaced meanwhile is seen whole, before or after. Inside an open transaction on the library's connection it sees that transaction's own writes and snapshot.
  - *Retention.* A flow is readable only while its record is kept: the purge deletes ended flows older than the retention you give it, and erasure deletes them all. When the newest flow's record is gone the result is `null`, exactly as for a scope that never had one, even if an older record is still there (for example one the purge skipped because another transaction held it); the next flow that starts is reported again. `null` therefore does not prove that the scope never had a flow.

Reservations are described in [TransactionalConsume](#transactionalconsume), the cache in [The optional read cache](#the-optional-read-cache), and what is and is not qualified in [Qualification and supported platforms](#qualification-and-supported-platforms).

## Invalidation, erasure and the purge

`VerificationFactory::fromPdo()` takes an optional `VerificationReadCacheInterface` (`cache`); without one the cache parts of the reports are `NotApplicable`.

- **`invalidateAllFor`.** Under each scope's lock every live flow (`open`, `active`, `consuming`) becomes `invalidated`, releases its slot and loses any reservation proof; the ledger, the stored codes and the budget are kept, so an invalidated code is dead, a guess with it is charged like any wrong code, and the cooldown still holds. It never creates a scope and needs no registered policy (a purpose that was removed can still be invalidated). A flow started after a scope was visited, or in one not yet visited, is not invalidated: when you need more, block `startFlow` and `verify` for the account first. With a purpose it is atomic for that scope; without one it visits the actor's scopes in the order of their ids, each atomic under its own lock but not atomic as a whole. With `Library` ownership every scope is its own committed transaction and the cache is dropped after the commit (a failure to drop is reported as `cacheCleanupFailed` and never undoes the invalidation), and the drop is also attempted when a later scope fails after earlier ones committed, or when a commit's outcome is unknown, so a working cache does not keep a stale view of what did commit (the original failure is the one raised, and a cache that is down stays stale up to the lifetime); with `Consumer` ownership all scopes join the consumer's transaction and the consumer drops cached views itself, because the library cannot know when that transaction commits.
- **`eraseActor`** (`Library` ownership only; refused inside an open transaction). Stop `startFlow` and `verify` for the actor first: a call during or after the erasure creates new state, and a later use of the same id starts without its protection history. Per scope under its lock, in batches of 100: the flows are picked with a plain read before the transaction, then each is locked by its id with `FOR UPDATE SKIP LOCKED` and deleted by primary key after its code (`consuming` flows included), then the scope row once it has none. Every statement that locks a flow or a code names one row, so the server has no reason to read, and lock, the rows of other actors (proved by `BatchLockTest`). A request that is already waiting for the scope holds its unique key; the scope row is then left for the next pass, which takes its turn after that request, so the two never deadlock (proved by `LockOrderTest`). A flow row, or the stored code row of a flow, that another transaction holds is skipped, never waited for (a flow whose code is locked is deferred whole, so no ledger/code pair is left half-erased); each pass over a scope pages forward by id, so a page whose rows are all deferred cannot hide eligible rows behind it; when rows, the scope row included, are still held after three consecutive passes that deleted nothing, the report says `database: Failed` (the rows that could be erased were) and a rerun (idempotent) finishes it. The scope row itself is waited for up to the connection's lock timeout. The report keeps the three components apart: `database`, `cache` (`NotApplicable` without a cache; `Failed` when dropping it failed) and `throttle` (`NotApplicable` for the built-in throttle, whose data is in the library's tables, and for `NullThrottle`; `Erased`/`Failed` for a replacement implementing `ErasableIssuanceThrottleInterface`; `NotErasable` for one that does not). `isComplete()` is true only when every component is `Erased` or `NotApplicable`, and only that claims a complete erasure. A rerun retries the `Failed` components and may fail again, so the report of each run is checked; `NotErasable` is not changed by a rerun (the consumer erases that throttle's data itself or replaces the throttle). When a batch fails with an error, the error reaches the caller instead of a report; the scopes already erased stay erased, and a drop of the actor's cached views is attempted before the error propagates (a failed drop is then only logged).
- **The purge** (`Maatify\Verification\Service\PurgeExpiredCodes`, scheduled by the host; the library never runs it itself; library-owned transactions only). `run(retentionSeconds)` first ends live flows past their time (`open`/`active` become `expired`, a `consuming` flow past its reservation end becomes `consume_unconfirmed`), per scope under that scope's lock, skipping a scope another transaction holds and any flow row a consumer holds (`FOR UPDATE SKIP LOCKED`, so a pending reservation is never waited for). It then deletes, in `SKIP LOCKED` batches, locking the ledger rows first and then their code rows, with no scope lock (a flow whose ledger row or stored code row is held elsewhere is deferred whole), ended flows created before `now - retention` with their codes, except a `consumed` flow whose budget reset is still pending (its `budget_mark` is above the scope's `failure_base`). Last, it deletes a scope row only when no ledger row refers to it and its budget window is over, both checked again after locking that scope row itself with `SKIP LOCKED`. Every phase picks its candidates with a plain read before the transaction that locks them, and every statement that locks a flow or a code names one row by a unique key, so the server has no reason to read, and lock, the rows of other actors, and a request that commits in between never fails the run with a snapshot conflict (proved by `BatchLockTest`). The cost is one or more statements per row, so a large backlog takes longer to delete than a multi-row `DELETE` would. Every phase pages forward by id, so a candidate it had to skip or defer never hides the eligible ones behind it. A run is bounded by `maxBatches` batches of `batchSize` rows per phase; what the ceiling leaves is taken by the next run. A live flow is never deleted. A retention shorter than `minimumRetentionSeconds()` (the longest of the cooldown window, the budget window and the issuance windows of the registered policies) is refused with `RetentionTooShortException` before anything changes, because those counters read the ledger; raise the retention before raising a window. A concurrent operation that finds the scope it just created gone re-creates and re-locks it (up to three attempts in a library-owned transaction) and otherwise fails closed.

## TransactionalConsume

`verify(..., ConsumeModeEnum::TransactionalConsume)` checks the code exactly as `ImmediateConsume` does, in its own library-owned transaction, but on a correct code it **reserves** the flow instead of consuming it. The consumer then runs its own transaction and calls `finalizeConsumption` inside it; the consumption is final only if that transaction commits. The mode is chosen by the caller for each call and is never implied.

- **The reservation.** The flow becomes `consuming` with a random token, a reservation end `consume_until` (the call's clock reading plus `consumeReservationSeconds`, the factory argument, default 30 and at most `CoreVerificationService::MAX_RESERVATION_SECONDS`, never beyond the flow's own expiry) and a budget mark (the scope's `failure_total` at that moment). It keeps its live slot and its stored code, so it still counts against `maxLiveFlows`. A correct code is not a guess: no attempt and no budget failure are charged. `VerificationSuccessDTO::$reservation` carries the `ConsumeReservation`; its token is kept out of dumps, traces and serialization.
- **`finalizeConsumption`** (`Consumer` ownership only; `NoActiveTransactionException` without an open transaction, and nothing changes). One statement on the flow's row: `consuming` becomes `consumed`, the slot is freed and the end is stamped, only while the token matches, the reservation has not ended and the flow has not expired; otherwise, a reservation that was already finalized or released included, `ConsumptionNotReservedException` and the consumer must roll back its own effect. It takes no scope lock and writes no budget, so it never blocks a failure recorded by another connection. It returns a `CacheInvalidationHandleInterface` to call after the consumer's commit; the handle drops the actor's cached views, does nothing without a cache and never raises. It runs on the connection given to `VerificationFactory::fromPdo()` with plain SQL (it does not use a `php-persistence` transaction receipt, whose `PendingHost` result does not prove a commit), so the consumer's transaction must be open on that same connection. The library cannot see the consumer's commit and does not try: the flow's row state is the only truth. When your transaction also calls `startFlow`, `invalidateAllFor` or `releaseIssuance`, which lock the scope, call `finalizeConsumption` first.
- **`releaseConsumption`** (`Library` ownership only). After the consumer's rollback is confirmed, `consuming` returns to `active` with the slot kept, under the same conditions as `finalizeConsumption` (token, reservation not ended, flow not expired). The row is locked with `FOR UPDATE SKIP LOCKED`: a row the consumer still holds (it ran `finalizeConsumption` and has not ended its transaction) is never waited for and the answer is `false`. After the consumer's commit the flow is `consumed` and the answer is `false`. A flow whose outcome cannot be established is never restored. The restoration is justified only when the consumption and the consumer's functional effect were in the same database transaction; the library cannot verify that, so it is a contract on the consumer.
- **A reservation that runs out.** Whoever holds the scope lock ends it (`startFlow`, `verify`, and the purge): `consuming` becomes `consume_unconfirmed`, which frees the slot and is terminal, never restored. A reservation whose row a consumer holds is skipped, never waited for, and stays `consuming` until the consumer is done. `inspect` does not show a reservation that has ended as a live flow.
- **Other operations.** `startFlow` never supersedes a `consuming` flow (`AlreadyActiveDTO`, the same answer as for an active flow, so `startFlow` does not tell a reserved flow from an active one), `invalidateAllFor` ends a reservation and a later `finalizeConsumption` then fails closed (when a consumer's open transaction has already finalized it, the invalidation waits for that transaction without holding the scope, so the two do not deadlock, as `LockOrderTest` proves: with `Library` ownership it lets the scope go and comes back, and only its third and last visit waits with the scope locked; with `Consumer` ownership it locks the actor's reserved flows before any scope), `eraseActor` skips a row the consumer holds and reports `database: Failed` until a rerun, and a second `verify` while a flow is reserved is refused with the neutral failure and charged like a wrong code.
- **The budget.** Because `finalizeConsumption` takes no scope lock, a successful reserved consumption leaves a pending reset instead of writing one: the flow's budget mark. The next library operation that holds the scope lock, `verify` (before it reads or writes the budget) or `startFlow`, applies it: `failure_base` rises to the highest mark of a `consumed` flow (never above `failure_total`), so failures recorded after the reservation stay counted and a rolled-back or released reservation changes nothing. When a failure remains after the mark the budget window restarts at the instant of application (stricter, never weaker); when none remains the window is cleared. It is applied once: after the base reaches the mark nothing is written and the window is not restarted again. The purge keeps such a flow until the reset has been applied. `inspect` reads the budget as if the pending reset were applied at the current instant and writes nothing. One private helper holds the rule for all three.
- **What the library does not do.** It cannot prove that the consumer's functional effect shares the transaction of `finalizeConsumption`, cannot learn a commit outcome, and does not stop a consumer from ignoring a failed `finalizeConsumption`; these are the consumer's contract. Behavior is proven on MariaDB 11.4 only. The eligibility-neutrality timing gate and cache parity are in [Qualification and supported platforms](#qualification-and-supported-platforms).

## The optional read cache

Nothing requires a cache: without one every `inspect` reads the database. The cache accelerates one read, `inspect(..., ReadConsistencyEnum::Cached)`, which is for display only (never a protection key or a decision), and the database stays the only truth.

- **Configuration.** The consumer passes a `VerificationReadCacheInterface` as the `cache` argument of `VerificationFactory::fromPdo()` and may set `readCacheTtlSeconds` (default 30, 1 to `CoreVerificationService::MAX_READ_CACHE_TTL_SECONDS` = 300), the ceiling on how long a view is served. The library never detects or enables a cache by itself, and `Fresh` (the default) never touches it.
- **The read token.** `ValueObject\ReadToken` (public, `final readonly`) is what `beginRead` returns and `put` takes: the actor and the opaque, non-empty generation the cache observed before the database read began. `put` stores the view only while that generation is still current, so a read that started before an invalidation or an erasure can never refill the cache. A token with an empty generation throws `InvalidValueException`.
- **What is read and when.** A `Cached` read takes the entry if there is one, re-read against the clock: a flow that has expired is dropped and a start time that has passed is cleared, so time never waits for the lifetime. What the clock cannot recompute (the exhausted flag, the attempts left) may lag by the lifetime. On a miss the engine observes the actor's generation first (`beginRead`), then reads the database, then `put`s the view with that token; a write that invalidated the actor in between makes the `put` refuse, so a view older than a write is never stored. Two reads are never stored. Inside an open transaction on the library's connection a `Cached` read is the `Fresh` read and touches no cache, because what it sees (its own uncommitted writes, or a snapshot older than a committed write and its drop) is not what other readers may be shown. And a view that shows a reserved (`consuming`) flow is not stored: the reservation ends before the flow expires, and the view, which never exposes the reservation, cannot carry that end. Nothing but `inspect` reads the cache: start, materialize, verify, release, the cooldown, the ladder, the floor and the guess budget are decided from the database alone.
- **When it is dropped.** After the commit of every write the library commits itself (`Library` ownership): `startFlow`, `materialize`, `prepareWithoutCode`, `issue`, `verify` (a recorded failure and a reservation included), `releaseIssuance`, `releaseConsumption`, `invalidateAllFor` and `eraseActor`; for the single-flow writes the drop runs in a `finally`, so a commit whose outcome is unknown is covered too. `invalidateAllFor` and `eraseActor` commit scope by scope and attempt the drop after their loop, and also when they fail part-way, as follows. `eraseActor` attempts it on any failure. `invalidateAllFor` (`Library` ownership) attempts it when an earlier scope's invalidation already committed, even if the next scope was rolled back, and when a commit's outcome is unknown, even with a count of zero (a lost commit answer leaves the count unchanged though the scope may be invalidated); it skips the drop only on a confirmed rollback (the retryable `VerificationInfrastructureException`) with no earlier invalidation. An attempt is not a guaranteed drop: a cache that is down stays stale up to the lifetime. The caller gets the original failure and nothing is rerun. With `Consumer` ownership the consumer's commit is not visible to the library, so the consumer drops the actor itself, and `finalizeConsumption` returns the `CacheInvalidationHandleInterface` for that. The purge drops nothing: what it ends is time-driven, which the clock answers.
- **Failure.** A cache that cannot answer throws `VerificationInfrastructureException` from any method; that failure is swallowed and logged and the call goes on from the database. A defect of the cache itself (any other throwable) is not hidden on a read (`get`, `beginRead`, `put` raise it) but never reaches the result of a write: the drop after a commit runs when the work is already final, so whatever it raises is logged (an outage as a warning, a defect at error level), and never replaces a committed verification or the error being propagated (proved in `CacheCleanupIsolationTest`). A failed drop is reported only where a report is returned: as `InvalidationReportDTO::cacheCleanupFailed` from `invalidateAllFor`, and as `cache: Failed` in the `ErasureReportDTO` of `eraseActor`. When the operation's own failure propagates, no report is returned and a failed drop is only logged; otherwise the staleness is bounded by the lifetime. The proof is a scenario of decisions and views run three times, with no cache, a working one and one that throws on every call, and again with a real Redis and with Redis down: the observable results are identical.
- **Conformance.** A cache conforms only if `put` is an atomic compare-and-set on the actor generation. `ReadCacheConformance::failures($factory, $passSeconds)` is plain PHP and returns what a cache gets wrong (a miss, fidelity, a stale token, a refill after invalidation, every purpose dropped, isolation of actors and purposes, repeated invalidation, a non-positive lifetime, expiry); an empty list is conformant. It proves the sequential contract. Atomicity under concurrency cannot be shown from one process, so an adapter's own tests must race `put` against `invalidateActor` on the real backend; this package does so for its reference Redis cache with real processes, and keeps a non-atomic adapter as the negative control.
- **Redis.** Optional adapters ship in the package; see the next section.

## The optional Redis layer

Nothing requires Redis, and nothing in the core knows it exists. The layer is a set of classes under `Maatify\Verification\Adapter\Redis\` that an application opts into; `composer.json` carries it only as `suggest` (`ext-redis` or `predis/predis`), so installing the package adds no Redis client and loading the core never asks for one. The repository's own `require-dev` lists both `predis/predis` and `ext-redis` (pinned to 6.3.0 in CI) so that both bridges are verified; that is a development requirement of this repository and does not make either a requirement of a consumer. Redis is never a source of truth: every verification decision (the code check, the cooldown ladder, the floor and the guess budget) stays in MariaDB. What Redis adds is display caching and an earlier issuance refusal; the refusals of the Redis throttle are Redis's own decisions, so a flush or restart loses its counts (a weaker limit there, never a stricter one) and the cached views, nothing else.

- **What ships.** `ScriptClientInterface` (one method, `eval(string $script, list<string> $keys, list<string|int> $arguments): int|string|list<mixed>|null`), the two adapters `RedisReadCache` (a `VerificationReadCacheInterface`) and `RedisIssuanceThrottle` (an `ErasableIssuanceThrottleInterface`), and two thin bridges, `Client\PhpRedisScriptClient` (`\Redis` from `ext-redis`) and `Client\PredisScriptClient` (`Predis\ClientInterface`). Wiring is the optional `cache` and `throttle` arguments of `VerificationFactory::fromPdo()`; a bridge is built from a client object you create, so the application owns the connection, AUTH, TLS, the database and reconnection.
- **Prefix and history (mandatory).** Each adapter takes a non-empty `prefix` and a `history` array with no default (omitting the PHP argument is an `ArgumentCountError`; a malformed value is an `InvalidValueException`): `['complete' => bool, 'retired' => list<['prefix' => string, 'purposes' => list<string>, 'maxTtlSeconds' => int]>]`. It declares every earlier prefix and purpose this deployment ever wrote under. A malformed declaration throws `InvalidValueException` at construction. Erasure covers (current and retired prefixes) x (registry purposes, declared purposes and the purposes found in the actor's index), deletes and verifies inside one script, and reports success only when the script confirms every key is gone **and** `complete` is `true`; otherwise `invalidateActor` and `eraseActor` fail (reported as `Failed`, never `Erased`). Rotating a prefix (after a restore, a rollback or a flush of unknown scope) means moving the old prefix into `retired`. `maxTtlSeconds` is the longest lifetime a key under that prefix may have been given by any configuration that wrote there: `RedisReadCache::KEY_SECONDS` (86400) for the cache, the widest issuance window for the throttle. If you cannot establish it, declare `complete` as `false`. An entry for the current prefix declares purposes you removed from the registry. A key with no lifetime, or with one above its declared bound, contradicts the declaration, so the erasure deletes what it found and still fails. When you remove an adapter its part of the report becomes `NotApplicable` while its keys may still exist: flush its instance, or wait out a proven bound, before you treat an erasure as complete.
- **Reply meaning.** A bridge only normalizes transport (nil, integer, string, list) and raises a non-retryable `VerificationInfrastructureException` (the client's own exception as its cause) on every failed command or server error; it never runs a script twice. The adapters pass that exception on as it is and convert nothing else, so a client that throws anything else (or a `TypeError`) is not reported as an outage. The adapters decide what a reply means: a destructive operation succeeds only on exactly `1`; the throttle allows on `0`, refuses on a positive integer (`VerificationRateLimitedException`), and treats anything else, including a negative or missing reply, as `VerificationInfrastructureException`; the cache treats a missing entry, or a well-formed entry of another generation, as a miss, and anything that is not exactly the stored schema (a JSON object with exactly its keys, their types, the flows as a JSON array of three-item JSON arrays, so neither `{}` nor a row or list written as an object with numeric keys passes for a list, and every time in the exact stored format, so a normalized invalid date or a time with a null byte is refused) as a non-retryable infrastructure failure (an entry that is not JSON keeps the parser's error as its cause), which the engine logs before it reads the database. A cache failure is swallowed and logged by the engine; a throttle failure fails closed.
- **Reconnection.** The bridges never reconnect, retry or manage a connection. Predis and the RESP client used in the tests reconnect on the next command after the server returns. ext-redis, measured, does not: once a command has found the server gone it stays disconnected until its owner calls `connect()` again, so the cache is bypassed and the throttle keeps failing closed until the application reconnects. In the disposable test setup nothing is persisted, so a restart of Redis forgets throttle counts and cached views. In production the cache instance is also unpersisted, but the throttle instance is persisted (AOF), as *Operational requirements* below asks, so its counts are lost only conditionally (without persistence, with data loss, an eviction or a rollback) and a clean restart of a correctly persisted throttle keeps them; the cooldown ladder, the floor and the guess budget are in MariaDB and survive it.
- **One policy per throttle namespace.** All writers that share a throttle prefix must be built from identical issuance limits. Every consume prunes the counts older than the *calling* registry's widest window and sets the key's lifetime from it, so a shorter-window writer deletes counts a longer-window writer still needs (witnessed on real Redis: two 30-minute-old counts, a 3600 s limit of 2 refuses; after a 60 s writer consumes, the 3600 s writer allows). The history declaration does not change this: it governs erasure only, and erasure support for retired prefixes is not mixed-policy rate-limit enforcement. Supported transition: stop the old writers, start the new ones on a new prefix and declare the old prefix in `history.retired` (its counts are not carried over, a documented loss of the old window's history; lengthening a window also starts under-counting until it refills). Mixed-policy writers are unsupported.
- **Limits.** The adapter accepts policy issuance windows of 1 to `RedisIssuanceThrottle::MAX_WINDOW_SECONDS` (2,678,400, 31 days) with 1 to `MAX_ALLOWED` (1,000,000) issuances, and history bounds (`maxTtlSeconds`) of 1 to 2,678,400 seconds, so no millisecond conversion can overflow or lose precision; a registry or history beyond that throws `InvalidValueException` at construction. These limits belong to the adapter: a policy the core accepts can be refused here.
- **Time.** The throttle measures its window by Redis `TIME` inside its script (the one sanctioned second clock; the cache and every other class read none), so a skewed application clock cannot reopen a window. The index of a purpose set never expires before a key it points to.
- **Client preconditions.** Refused at construction (`InvalidValueException`): ext-redis not connected, a client-side `OPT_PREFIX`, a serializer or compression, a non-positive connect or read timeout, or `OPT_MAX_RETRIES` outside `0..PhpRedisScriptClient::MAX_RETRIES` (100); Predis with a `prefix` option, a non-single-node (aggregate) connection, a `timeout` or `read_write_timeout` that is not set explicitly to a positive finite number (an absent value falls back to a PHP ini default the bridge cannot see), or automatic retries (a `retry` connection parameter other than a `Predis\Retry\Retry` with 0 retries; without the parameter Predis does not retry). The retry rules are proven, not assumed: with a fault proxy that drops the reply of an EVAL, the script ran exactly once at `OPT_MAX_RETRIES` 0, 1, 10 (the default) and 100 on ext-redis, and on Predis without retries; Predis with one retry ran it twice. The bridges read the client's configuration once, at construction: do not change a client's options while it is wired. What each client option does is in the table under *Client options: enforced or precondition*; whatever is not detectable is a precondition on you, not a runtime check.
- **Operational requirements (production), as distinct from the test setup.** Use **two separate Redis instances**, one per component. The **cache** instance has no persistence (`save ""`, `appendonly no`), no replicas, no failover and no snapshot restore, and may evict: an eviction is a miss and an orphan entry is never served (tested). The **throttle** instance uses `maxmemory-policy noeviction` and persistence suited to the count loss you accept (AOF), because eviction, a restart or a rollback only weaken its limit. The integration suite runs **one disposable instance, `noeviction`, no persistence, for both**: that is a test convenience, not a production setup. Single node Redis 7.x only; Cluster, Sentinel and replicas used for reads are unsupported.
- **Required command permissions.** The bridges call `EVAL`, and the scripts call `GET`, `SET`, `SADD`, `EXPIRE`, `PEXPIRE`, `PTTL`, `TYPE`, `EXISTS`, `DEL`, `SMEMBERS`, `TIME`, `ZADD`, `ZREMRANGEBYSCORE`, `ZRANGEBYSCORE` and `ZSCORE`; the user must be allowed all of them. A Lua script is not rolled back: the scripts check key types before their first write, but an error after a write for another reason, such as an ACL that denies `EXPIRE`, leaves a written key without a lifetime (witnessed on real Redis), so a partial ACL is outside the supported configuration and no TTL or erasure guarantee holds under it. AUTH, ACL and TLS belong to the connection you create; the package claims no AUTH or TLS support beyond the single ACL scenario that test covers, and none for TLS.
- **History is an attestation.** `history.complete: true` is the operator's statement, for this Redis instance and database only, that every key any version of the application wrote under this adapter within its lifetime bound is under the current prefix and purposes or under a `retired` entry. The library cannot check it. Until completeness is shown, the report stays incomplete (`Failed`, never `Erased`). It is shown by one of: the history is supplied and attested; a proven historical upper bound (the largest lifetime across every configuration that ever wrote under the prefix) is known and has elapsed since the last undocumented change; or the operator flushes the instance itself (a flush of the cache instance is no proof for the throttle instance). Expiry proves completeness only with a known, proven bound: an unknown bound cannot be resolved by waiting alone and the report stays incomplete.
- **Rollback of Redis history** (failover to a lagging replica, snapshot restore) is outside the supported mode for the cache: before `Cached` serves again, rotate the prefix (declare the old one in `retired`) or flush the isolated cache instance, and if neither is possible run with no cache (`cache = null`, so `Cached` behaves as `Fresh`). The same step recovers a lost or rolled-back throttle only in that its counts restart empty.
- **Client options: enforced or precondition.**

  | Client | Enforced at construction (`InvalidValueException`/`CapabilityUnavailableException`) | Precondition on you (not detectable) |
  |---|---|---|
  | both | the prerequisite is installed (`CapabilityUnavailableException` when `ext-redis` is not loaded or `predis/predis` is not installed) and the object is a client of the right type (`InvalidValueException`) | single node Redis 7.x, no replica reads, no failover losing writes, persistence as above, AUTH/ACL/TLS and database choice, the commands above permitted |
  | ext-redis | connected; no `OPT_PREFIX`; no serializer or compression; positive connect and read timeouts; `OPT_MAX_RETRIES` in 0..100 (proven by a fault proxy that an EVAL whose reply was lost is not re-run at 0, 1, 10, 100) | do not change the client's options while it is wired (read once); reconnect after the server was gone |
  | Predis | no `prefix` option; not an aggregate connection; explicit positive finite `timeout` and `read_write_timeout`; no automatic retries (`retry`) | the same, with Predis reconnecting by itself; no `persistent` connection before Predis 3.9.0, where the next request can read a reply that an interrupted one left behind ([GHSA-76pm-m236-89rf](https://github.com/predis/predis/security/advisories/GHSA-76pm-m236-89rf)); persistent connections are not covered by the tests |

- **Supported and tested.** Redis 7.4 single node (disposable), `ext-redis` 6.3.0 and `predis/predis` 3.9.0 on PHP 8.4, 8.5 and 8.6, plus a hand-written RESP client as a third implementation of the port. Redis Cluster, Sentinel, replicas used for reads are not supported. The shipped scripts answer with an integer, a string, a list or nothing, never with a status reply, and a status reply never counts as a success: phpredis returns `true` for it and Predis an object for the common ones (`OK`, `QUEUED`), which the bridges reject as an unsupported type; Predis returns any other status text as a string, and a destructive operation succeeds only on the integer `1`. Measured on 7.4 with `noeviction` and a server that refuses writes: a script is refused for memory only at its first write command, and a command flagged as a write (even a sorted-set trim of a missing key) counts. The cache store starts with a plain `SET`, so it gets the server's OOM error and fails as an infrastructure failure with nothing stored; the throttle script starts with a trim, so it finishes and records, and every success has its count. A script that errors after a write is not rolled back, so the scripts check the types of their keys before the first write.
- **Your own client.** Implement `ScriptClientInterface` over any client, and check an own throttle with `IssuanceThrottleConformance::failures($factory, $passSeconds)` (plain PHP, like `ReadCacheConformance`); the built-in table-backed throttle passes the same suite through real ledger commits. The suite proves the sequential contract; atomicity between processes needs your own race test on the real backend.
- **Hosting.** The cache keys by actor id, so a key holds personal data until it expires or is erased; the layer holds no code, no fingerprint and no key material (proven by a scan of every key and value after a scenario). Use a prefix per deployment generation and a Redis that is not shared with untrusted tenants.

## Verification of the contract

- Unit tests pin the signatures of every exposed interface (`tests/Unit/Contract/PublicSurfaceTest.php`), and cover the constructors and invariants of the value, policy and result types, the identity rules, the policy constraints, the secrecy of secret-carrying types and the exception hierarchy.
- The Consumer Verification Harness (`composer verify:consumer`, two clean states) loads the contract through the production autoloader of an installed package, builds policies, implements the extension points from outside the package, applies the shipped schema, and runs a realistic workflow through `CoreVerificationService` (issue, cooldown refusal, inspect, wrong code, correct code, replay) with the observable results checked. It also runs the first shipped example from the installed package.

## Distribution

The distributed archive leaves out, through `.gitattributes`, what only this repository uses: the governance files (`AGENTS.md`, `.agents/`, `.claude/`, `docs/php-engineering-standards/`, `docs/decisions/`), the design and its records (`docs/design.md`, `docs/build-plan.md`, `docs/verification-package-evidence/`, `docs/verification/`), the CI files (`.github/`, `scripts/lint-workflows.sh`), the two tests that read them (`StandardsAdoptionTest`, `DefaultActorTypeAuthorityTest`), and the release verification with its tests (`scripts/release/`, `tests/Unit/Release/`), which needs the Git repository. The shipped documentation links to these files only through absolute repository URLs.

## Qualification and supported platforms

**Supported and tested.** PHP `^8.4` (Composer eligibility) with the minors verified in CI: 8.4 on the lowest and the latest resolved dependencies, 8.5 and 8.6 on the latest; before Composer runs, `scripts/verify-php-interpreter.php` proves that the interpreter is a Stable release of the tested minor. This is compatibility evidence and not a security certification of a PHP version: the project that runs PHP owns that choice. Database: **MariaDB 11.4 only** (InnoDB, `CHECK` constraints, `SKIP LOCKED`, row locks, a binary collation for identities), proven by the integration suite on every CI run. Redis 7.4 (single node) is proven for the shipped optional Redis layer, with `ext-redis` 6.3.0 and `predis/predis` 3.9.0.

**Not supported, because not tested.** MySQL, MariaDB versions other than 11.4, PostgreSQL, SQLite, Redis Cluster, and any other engine. The schema relies on engine-specific behavior, so an untested engine is not claimed even where the SQL happens to run; support is declared only for what a test proves, and a new engine needs its own qualification.

**The qualification gates, and what each does and does not prove.**

| Gate | Where | Proves | Does not prove |
|---|---|---|---|
| Eligibility neutrality | `Integration\Engine\EligibilityNeutralityTest` | For the scenario it runs, a subject whose code exists and one whose flow was prepared without a code (and, with the cache off, one never prepared) get identical outputs from the service step by step: the refusal of a repeated preparation, every result and refusal, every view, validity and attempts, the cooldown ladder and floor, both counters, the effect of a failed delivery; with the cache off, on and broken. It covers the exercised outcomes only, on MariaDB 11.4, not every possible input or sequence | A universal indistinguishability guarantee, or anything about the Host: what it sends, logs or answers, and how fast, is the Host's to keep neutral |
| Preparation without a code | `Integration\Engine\PrepareWithoutCodeTest` | A match forced into the comparison is refused and charged in both consume modes, with nothing consumed, reserved or reset; one preparation wins in both orders and in races; both commands send the same number of statements and ask for the same keys, also after a rotation and when a key is unavailable; a `verify` on another connection waits for either preparation (the server reports the lock timeout), and does not when one is skipped | Anything about work outside the library |
| Attempts after a success | `Integration\Engine\AttemptsAfterConsumptionTest` | After one session proves a code, another session reads, is refused and starts the same as for a flow without a code: by flow id and implicitly, down to the limit, at the limit, inside the cooldown and after it, after a replacement, an expiry and an invalidation, after a key rotation and with the stored key gone, with the cache; the budget is the same too: its last unit, the refusal and the wait after it, a replacement, the end of the window, and a window that the success started; two concurrent correct attempts succeed once and count twice, and share the last unit; a key fault charges nothing; the used code opens nothing again; under other policies a success resets the budget and ends the flow, and a reservation, its rollback and its finalization behave the same under both kinds of policy | Equality under `TransactionalConsume`, or of response times after a success |
| Timing distribution | `Integration\Engine\EligibilityTimingTest` | The latency distributions of the preparation, of a refused `verify` and of `inspect`, with and without a code, over interleaved independent subjects, agree at the median and the 90th percentile within a stated tolerance (35% or 0.4 ms, whichever is larger); a deliberate 3 ms delay in one cohort and a preparation skipped for one cohort are caught; a deterministic companion proves a refused `verify` sends the same number of statements with and without a code | Resistance to a remote observer: network jitter and Host code are outside the library, and the comparison cannot see differences far below database round-trip noise (the fingerprint cost is microseconds) |
| One time source | `Unit\Tooling\ClockSourceTest`, `Integration\Engine\ClockSourceTest` | No shipped source reads the process clock or the database's clock; every stored and returned instant is the injected clock's, with the clock set months from real time. The one other clock is the Redis `TIME` in the script of the optional `RedisIssuanceThrottle`, and the scan accepts it there only | Anything about the injected clock's own accuracy |
| Dependency boundary | `Unit\Tooling\DependencyBoundaryTest` | `require` is exactly the direct runtime contracts the sources use, every one is used, and nothing imports an undeclared package; a Redis client is named only in the two optional bridges | Transitive dependencies (those are `composer audit`'s job in CI) |
| Examples | `composer verify:examples` | Every file in `examples/` runs against a disposable MariaDB through the production autoloader | That a Host's integration is correct |
| Consumer harness | `composer verify:consumer` | Installation as a dependency from two clean states, the schema, and the core workflow through the public API | Behavior beyond that workflow (the integration suite covers it) |

## Security and trust boundaries

What the library guarantees, each proven by the tests this document names:

- A raw code or key never appears in a log, an exception message, a trace argument or a serialization; the code is returned only in the result that issues it (`issue` or `materialize`), to the caller that issued it (`reveal()` returns the same value on every call on that object), and only a keyed HMAC fingerprint is stored.
- The fingerprint comparison uses `hash_equals`, which compares the two fingerprints in constant time; that is not a claim that a whole request takes constant time. A refusal that has no code to compare with performs the same fingerprint work and the same database statements (shown by the statement-count test), and the latency distributions agree within the stated tolerance on one backend; end-to-end timing, as a remote observer sees it, is outside what the library proves. Failures are charged to one shared budget per scope, so rotating flows or guessing across flows does not multiply attempts.
- Every decision is made from the database under the scope's lock, with the injected clock. The cache never decides, and a failing one falls back to the database. A throttle decides only whether a flow may start, never whether a code is accepted, and a failing one fails closed.
- A flow reserved for consumption gets the same answers as an active one from `startFlow` and `verify`, and an eligibility-neutral policy refuses release so a failed delivery changes nothing the library reports. This is the library's contract for the paths the tests exercise, not a statement about the Host's responses.

The [management search](#management-search) is an operator surface: it names actors, shows their verification activity and is outside eligibility neutrality. The Host authorizes who may call it, and never serves it to the actor being verified or to an anonymous caller.

What the Host owns and the library cannot do: provide and rotate the HMAC master keys (at least 32 random bytes, versioned), deliver the code, decide whether an account exists and which of `materialize` and `prepareWithoutCode` to call, share one database transaction between its effect and `finalizeConsumption`, confirm a rollback before `releaseConsumption`, call `CacheInvalidationHandleInterface::invalidate()` and drop the cache after its own commits (`Consumer` ownership), schedule the purge and choose its retention, bound public request rates and the growth of scope rows created from public input, and keep its own responses and timing neutral. These are Host responsibilities by design, not defects.

The qualification gates above are engineering evidence. Passing them does not publish a version, and a release candidate is not a Stable release.
