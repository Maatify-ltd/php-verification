# Usage Guide — maatify/php-verification

This guide is for an application that wants one-time verification flows (email or phone codes, recovery codes, tokens) without writing the state machine itself. The canonical contract is [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md); the guide shows how to use it. Runnable code is in [`examples/`](../../examples/). This version is a **release candidate**: it does not establish a supported Stable release line.

## Fit

Use it when you need to issue a short-lived secret to an actor, verify it once, and have the retry limits, cooldowns and guess budget enforced for you, with the database as the only source of truth.

It is not a delivery service (it never sends the code), not an account system (it never learns whether an account exists), not a rate limiter for your HTTP layer, and not a session or password component. After a successful verification you act on the result yourself.

## Requirements

PHP `^8.4` with `ext-ctype`, `ext-pdo` and `ext-pdo_mysql`; **MariaDB 11.4** (the only qualified database); `maatify/exceptions`, `maatify/php-persistence`, `maatify/shared-common` (the clock) and `psr/log`, all installed by Composer. You provide: a PDO connection in exception mode, the schema from `schema/001_verification_tables.sql` applied once by your migration process, a `HashKeyProviderInterface` (versioned master keys of at least 32 random bytes), a `ClockInterface`, and one `VerificationPolicy` per `(actor type, purpose)` you use.

## Capability map

| You want to | Primary call | Walkthrough | Example |
|---|---|---|---|
| Issue a code and verify it | `issue`, `verify` | [1](#1-issue-and-verify) | [`01-issue-and-verify.php`](../../examples/01-issue-and-verify.php) |
| Send a new code when the user asks again | `issue`, `CooldownActiveDTO::retryAfterSeconds` | [1](#1-issue-and-verify) | [`01-issue-and-verify.php`](../../examples/01-issue-and-verify.php) |
| Send a link with a token instead of a code | `issue`, `verify` with a `CodeKindEnum::Token` policy | [1](#1-issue-and-verify) | [`07-token-link.php`](../../examples/07-token-link.php) |
| Show the user the state (attempts left, when they can retry) | `inspect` | [1](#1-issue-and-verify) | [`01-issue-and-verify.php`](../../examples/01-issue-and-verify.php) |
| Read the attempts remaining on the newest flow after it ended (did they run out?) | `latestFlow` | [1](#1-issue-and-verify) | [`01-issue-and-verify.php`](../../examples/01-issue-and-verify.php) |
| Take back a code whose delivery failed | `releaseIssuance` | [1](#1-issue-and-verify) | [`06-release-and-purge.php`](../../examples/06-release-and-purge.php) |
| Run a recovery flow that must not reveal whether an account exists | `startFlow`, `materialize` or `prepareWithoutCode`, `verify` with an eligibility-neutral policy | [2](#2-an-eligibility-neutral-recovery-flow) | [`02-eligibility-neutral-reset.php`](../../examples/02-eligibility-neutral-reset.php) |
| Consume the code in the same transaction as your own change | `verify` with `TransactionalConsume`, `finalizeConsumption`, `releaseConsumption` | [3](#3-consume-in-your-own-transaction) | [`03-transactional-consume.php`](../../examples/03-transactional-consume.php) |
| Speed up the read that renders the state | `inspect` with `ReadConsistencyEnum::Cached` and a cache | [4](#4-the-optional-read-cache) | [`04-read-cache.php`](../../examples/04-read-cache.php) |
| Cancel every live code of an actor | `invalidateAllFor` | [5](#5-invalidate-erase-and-purge) | [`04-read-cache.php`](../../examples/04-read-cache.php) (in your own transaction) |
| Erase an actor and check the report | `eraseActor`, `ErasureReportDTO::isComplete()` | [5](#5-invalidate-erase-and-purge) | [`01-issue-and-verify.php`](../../examples/01-issue-and-verify.php), [`05-redis-layer.php`](../../examples/05-redis-layer.php) (with a cache and a throttle) |
| Add a Redis read cache and an issuance throttle (optional) | `RedisReadCache`, `RedisIssuanceThrottle` through `PhpRedisScriptClient` or `PredisScriptClient` | [4](#4-the-optional-read-cache) | [`05-redis-layer.php`](../../examples/05-redis-layer.php) |
| Remove expired rows on a schedule | `PurgeExpiredCodes::run` | [5](#5-invalidate-erase-and-purge) | [`06-release-and-purge.php`](../../examples/06-release-and-purge.php) |
| Search, filter and count the flows and scopes of every actor (administration, support, monitoring) | `searchFlows`, `searchScopes` | [6](#6-search-across-actors) | [`08-management-search.php`](../../examples/08-management-search.php) |

## Setup once

```php
$service = VerificationFactory::fromPdo(
    $pdo,                                   // PDO, ERRMODE_EXCEPTION
    new VerificationPolicyRegistry([$policy]),
    $keys,                                  // your HashKeyProviderInterface
    $clock,                                 // Maatify\SharedCommon\Contracts\ClockInterface
);
```

The operations that start from an actor (`startFlow`, `issue`, `verify`, `inspect`, `latestFlow`, `invalidateAllFor`, `eraseActor`) take an explicit `ActorKey(ActorType, id)` (and a `VerificationPurpose`, except `eraseActor`, which has none, and `invalidateAllFor`, where it is optional); the others take what you were given earlier: a `FlowId`, an `IssuedCode` or a `ConsumeReservation`. A policy fixes the code kind and length, the lifetime, the attempts per flow, the shared guess budget, the cooldown ladder and the release allowance. A policy that would cancel a protection outright (an empty or descending ladder, a budget below the attempt limit, and the other structural refusals listed in the Reference) is refused when you build it; beyond that the strength of a valid policy is your choice and the library does not second-guess it. The range and the default of every setting are in [Policy settings](../../VERIFICATION_PACKAGE_REFERENCE.md#policy-settings). Two of them are easy to miss: a code or a link lives 24 hours at most, and without `issuanceLimits` of your own a scope gets 3 issuances in 5 minutes, 10 in an hour and 20 in 24 hours. `fromPdo()` also accepts a throttle, a logger, the deadlock retries, a read cache, the reservation length and the cache lifetime; see the Reference.

## 1. Issue and verify

**Input** an actor and a purpose, then the code the user typed. **Public call** `issue()` then `verify()`. **Result** `issue` returns `IssuedDTO`, which carries the code (`reveal()` returns it, the same value on every call on that object; only `issue` and `materialize` ever return a code), or `CooldownActiveDTO` / `AlreadyActiveDTO` (results, not errors); `verify` returns `VerificationSuccessDTO`, and every failure is an exception: a wrong, used, unknown or reserved code is `InvalidVerificationCodeException`, an expired flow `VerificationCodeExpiredException`, a flow without attempts left `VerificationAttemptsExhaustedException`, and an exhausted guess budget `VerificationBudgetExhaustedException`, which carries `retryAfterSeconds`. A wrong code for a live flow (`open` or `active`) costs that flow an attempt and the shared budget one failure; a refusal without such a flow (no live flow, an expired flow, a flow whose attempts are used up, a flow reserved for consumption) costs the budget only; and once the budget is exhausted a verification is refused before any comparison, with nothing more charged. **Boundary** you deliver the code and act on the success; the library never logs the code or returns it in any other result, and a refusal never echoes what was typed.

**Sending it again.** Call `issue()` again. Until the wait of the cooldown ladder is over it returns `CooldownActiveDTO` with `retryAfterSeconds`; after it, the default (`IssueModeEnum::ReplaceActive`) ends the live flow and returns a new code, and the earlier code is refused from then on. `IssueModeEnum::OnlyIfNoActive` keeps the live flow and returns `AlreadyActiveDTO` without a code, because a code is never returned twice. A flow reserved for consumption is never replaced, so `AlreadyActiveDTO` can come back in either mode. When the throttle refuses (the built-in one does once the scope has used the policy's `issuanceLimits`), `issue` and `startFlow` throw `VerificationRateLimitedException` with `retryAfterSeconds`.

**A token instead of a code.** With `CodeKindEnum::Token` the policy's `codeLength` is a number of random bytes (16 to 64) and the code is their unpadded base64url text, which needs no encoding in a URL. The calls are the same. `verify()` needs the actor as well as the token, so the link carries your own reference to the actor too, and the token of one actor is refused for another. Verify when the user confirms on your page, not when the link is opened: mail scanners and previews open links as well, and a token works once.

Catch the library's `VerificationExceptionInterface` for its refusals and the failures it classifies; each maps to an HTTP status through `maatify/exceptions`. It is not every exception: a storage error the library cannot classify reaches you as the original `PDOException`, a programming error as the original `Error`, and a dependency's own exception unwrapped (for example `InvalidTransactionConfigurationException` from `VerificationFactory::fromPdo()` or `purgeFromPdo()` when `maxDeadlockRetries` is outside 0 to 3). No exception, `VerificationInternalException` included, tells you by itself that a transaction rolled back: with `Consumer` ownership the library never rolls back your transaction, so you roll it back on any exception. `inspect()` is a read for display: live flows with their attempts left, whether the budget is exhausted, and when a new flow may start.

`latestFlow()` is the read for a flow that may have ended. `inspect()` stops showing a flow when it ends, and its `exhausted` is the shared budget, so do not infer "attempts used up" from a missing flow: a consumed flow disappears too. `latestFlow()` returns the newest flow with its start, expiry and attempts left, `live`, and `exhausted`, which is true only when that flow used all of its own attempts:

```php
$flow = $service->latestFlow($actor, $purpose);

if ($flow?->exhausted) {
    // This flow ran out of attempts: offer a new code when inspect() allows one.
}
```

It is always read from the database, so its `flowId` may be part of a protection key of yours; it is not a permission, and only `verify()` accepts a code. When a flow is neither live nor exhausted the result does not say why. `null` means no flow is on record: there never was one, or the purge or an erasure removed it. If you need the state of an ended flow for some time, keep the purge's retention at least that long.

**When delivery fails.** If you have **confirmed** that the code never left, give the issuance back:

```php
$released = $service->releaseIssuance($outcome->code);
```

`true` means the flow ended as released and its code is dead; `false` means nothing was released, for example because the code was already used or replaced. A released issuance is left out of the cooldown ladder, up to the policy's `maxReleasesPerWindow`, but the first step of the ladder still applies, it still counts towards the issuance limits, and it changes nothing in the guess budget. After an unknown outcome (a timeout from your mail provider) do not release: the code may have arrived. An eligibility-neutral policy refuses the call (`ReleaseNotAllowedException`).

## 2. An eligibility-neutral recovery flow

**Input** a subject you derived (for example an HMAC of the email) used as the actor id, and a policy built with `eligibilityNeutral: true` and `maxReleasesPerWindow: 0`. **Public call** `startFlow()` for every request; then, in the same place for both, `materialize($flowId)` when an account exists and `prepareWithoutCode($flowId)` when it does not. **Result** the subject with an account and the subject without one get the same results from the library in the outcomes the qualification tests exercise: the same flow, views, attempts, cooldown and refusals (which of the two prepared a flow is visible to someone who reads the tables, and nothing the service returns reports it; the operator's [management search](#6-search-across-actors) is outside this). **Boundary** you decide whether an account exists, which command to call and whether to send; `releaseIssuance` is refused for this policy, so a failed delivery changes nothing the library reports. Keep your own responses and timing neutral too: that part is yours.

```php
$account === null
    ? $service->prepareWithoutCode($flowId)
    : $deliver($service->materialize($flowId));
```

A flow prepared without a code stays open until it ends like any other and refuses every input, and no code can be issued for it later. A flow is prepared once, and an earlier code is never returned again. What a worker that runs again gets depends on the flow by then, not on which command prepared it:

- `FlowAlreadyMaterializedException` while the prepared flow is still live, and after its code was used or its issuance released;
- `ReservationSupersededException`, `FlowInvalidatedException`, `FlowExhaustedException` or `ReservationExpiredException` once it was replaced, invalidated, ran out of attempts, or was recorded as expired or deleted.

Each of these is final for that flow: end this delivery of the job and send nothing. Catching only the first one would reschedule work that is over. Whether to start a new flow is a separate decision of yours, made by a new `startFlow` under the cooldown and the limits, not by repeating the job.

Other failures are not about the flow, and what to do depends on the failure:

- **Retryable** (`isRetryable()` is true): a `VerificationInfrastructureException` for a deadlock, a snapshot conflict or a lock wait timeout, or a key that could not be supplied now. Nothing was kept, so the same call may run again.
- **Not retryable**, such as `VerificationKeyUnavailableException::invalid()` for a key or version that is wrong as configured: running it again cannot help. Fix the configuration first.
- **The answer to the commit was lost** (the storage error reaches you as it is). After `materialize`, treat the code as issued: do not repeat the call for that flow automatically. The code cannot be recovered, and if the commit went through a repeat gives you nothing to send; another code needs a new flow. After `prepareWithoutCode` there is no code to lose, so the same call may be repeated: it prepares the flow if that is still possible, or gives one of the refusals above.

**After a success.** With the default `ImmediateConsume` the code is used up for good, and `verify` tells the caller that proved it. Nobody else is told: the successful attempt counts once on the flow and once on the scope's guess budget, and the flow stays live and goes on counting attempts until its limit, its expiry, a replacement or an invalidation, exactly like the flow without a code. So take the proof from the result of `verify`, never from `live` or from the attempts, and do not keep a counter of your own. The budget of such a policy counts attempts, so a success does not reset it as it does elsewhere: it may take the last unit, and the next `verify` is then refused until the window ends, also on a new flow. Set `verificationFailureBudget` high enough for the honest use you expect in one window. `TransactionalConsume` keeps its own contract, in which a finalized reservation ends the flow visibly and resets the budget.

Skipping the second call still gives the same answers, but the library then does no preparation work for that subject, and a request that arrives meanwhile does not wait as it would for the other. Delivery takes time too: keep it out of what the requester can observe.

## 3. Consume in your own transaction

**Input** the code and your own database change. **Public call** `verify(..., mode: ConsumeModeEnum::TransactionalConsume)` outside any transaction, then in your transaction `finalizeConsumption($reservation)`. **Result** the first call reserves the flow (`isReserved()`), the second makes consumption part of your commit; call the returned handle's `invalidate()` after the commit. **Boundary** share one transaction between your effect and `finalizeConsumption`. If your transaction rolled back and you have **confirmed** it, call `releaseConsumption($reservation)` to give the code back; the database decides whether that is still possible. The library cannot see your commit, so a reservation you never finalize or release simply runs out.

`finalizeConsumption` throws `ConsumptionNotReservedException` when the reservation no longer holds: it ran out, the flow expired, it was already finalized or released, or `invalidateAllFor` ended it meanwhile. Your effect is then still in your open transaction, and the library never rolls that back, so roll back on this and on any other exception:

```php
$pdo->beginTransaction();

try {
    $changePassword();                                        // your effect
    $handle = $service->finalizeConsumption($reservation);
    $pdo->commit();
} catch (Throwable $failure) {
    if ($pdo->inTransaction()) {                              // a deadlock has already ended it
        $pdo->rollBack();
    }

    throw $failure;
}

$handle->invalidate();                                        // after the commit
```

After a confirmed rollback call `releaseConsumption($reservation)`; `false` means that the code was not given back, and the user needs a new one. When the commit itself failed you do not know its outcome, so confirm that it did not go through before you release.

## 4. The optional read cache

**Input** an implementation of `VerificationReadCacheInterface`; `InMemoryReadCache` ships and works for one process. **Public call** `inspect($actor, $purpose, ReadConsistencyEnum::Cached)`. **Result** the same view from the cache when it can, from the database otherwise; the library drops the actor after each of its own writes. A `Cached` read inside an open transaction on the library's connection reads the database and stores nothing, and a view showing a reserved flow is not stored, so neither can outlive what it shows. **Boundary** the cache is for display only and never decides; on a read, a cache infrastructure failure (`VerificationInfrastructureException`) is ignored and logged and the database answers, while any other error from the cache reaches you; the drop after a write never replaces its result or its original error. For Redis, ship-ready adapters exist (see the Redis layer below). A cache you write yourself must pass `ReadCacheConformance::failures($factory, $passSeconds)` (without the second argument the lifetime of an entry is not checked) and race `put` against `invalidateActor` on the real backend. With `Consumer` transaction ownership you drop the cache yourself after your commit.

**Redis layer (optional).** All instances that write one throttle prefix must use identical issuance limits; to change limits, move every writer to a new prefix and declare the old one in `history.retired` (the old counts are not carried over). **Input** a client you create (`\Redis` from ext-redis, or a Predis client with positive timeouts) wrapped in `PhpRedisScriptClient` or `PredisScriptClient`, then `new RedisReadCache($bridge, $registry, $prefix, $history)` and `new RedisIssuanceThrottle(...)`, passed as the `cache` and `throttle` arguments of `VerificationFactory::fromPdo()`. **Result** the same verification decisions, which always come from the database; the cache only speeds display reads and the Redis throttle refuses issuance early with a wait (a decision of Redis's own counts, which a flush or restart loses, weakening that limit and never tightening it). **Boundary** Redis is never a source of truth; use two instances (cache: no persistence, eviction allowed; throttle: `noeviction` and persistence) and permit every command the scripts use (the Package Reference lists them); the `history` declaration is mandatory and erasure is reported complete only when it is attested complete; a Redis outage disables the cache silently and makes the throttle fail closed. You own the connection: give a Predis client explicit positive `timeout` and `read_write_timeout`, and reconnect an `ext-redis` client yourself after the server was gone (it does not reconnect by itself). The Package Reference lists the client preconditions and the tested versions; `examples/05-redis-layer.php` runs it end to end.

## 5. Invalidate, erase and purge

**Input** an actor (and optionally a purpose) for `invalidateAllFor`; an actor for `eraseActor`; a retention in seconds for the purge. **Public call**

```php
$report = $service->invalidateAllFor($actor);          // InvalidationReportDTO: ->flowsInvalidated, ->cacheCleanupFailed
$erased = $service->eraseActor($actor);                // ErasureReportDTO: ->database, ->cache, ->throttle
$purged = VerificationFactory::purgeFromPdo($pdo, $registry, $clock)->run($retentionSeconds); // PurgeReportDTO
```

**Result** `invalidateAllFor` ends every live flow of the actor, `consuming` ones included, so a changed password or email kills outstanding codes (a runnable use is in [`04-read-cache.php`](../../examples/04-read-cache.php)). `eraseActor` deletes the actor's rows and reports each component (database, cache, throttle) with `ErasureStatusEnum`; the erasure is complete only when `isComplete()` is true, that is every component is `Erased` or `NotApplicable`. A `Failed` component can be retried by rerunning `eraseActor` (idempotent), but a rerun does not promise success: check `isComplete()` after each run, and a component that stays `Failed` (rows still held, a cache or throttle still down) needs its cause fixed. `NotErasable` never changes on a rerun: the throttle holds the actor's data and cannot erase it, so you erase it there yourself or use a throttle that implements `ErasableIssuanceThrottleInterface`. `PurgeExpiredCodes::run($retentionSeconds)` ends flows past their time and deletes old rows in bounded batches (a runnable use is in [`06-release-and-purge.php`](../../examples/06-release-and-purge.php)). **Boundary** `eraseActor` runs only in `Library` ownership (outside an open transaction); you schedule the purge, and a retention shorter than the longest window your registered policies count over is refused (`RetentionTooShortException`).

## 6. Search across actors

**Input** any of the filters of `FlowSearchCriteria` or `ScopeSearchCriteria`, and a `PageRequest` of `maatify/php-persistence` for the page and the sort. **Public call**

```php
$management = VerificationFactory::managementFromPdo($pdo, $registry, $clock);

$flows = $management->searchFlows(new FlowSearchCriteria(
    pageRequest: new PageRequest(page: 1, perPage: 50, sortBy: 'created_at'),
    actorType: new ActorType('customer'),
    statuses: [FlowStatusEnum::Pending, FlowStatusEnum::Expired],
    createdFrom: $since,
));                                                                   // PageResultDTO<FlowListItemDTO>

$spent = $management->searchScopes(new ScopeSearchCriteria(budgetExhausted: true)); // PageResultDTO<ScopeListItemDTO>
```

**Result** the items of the page, `total` on record and `filtered` matching, so a count is the `filtered` of a first page: flows started since midnight, flows that expired with no attempt (`statuses: [FlowStatusEnum::Expired]`, `maxAttemptsUsed: 0`), accounts that used up their guess budget. A status is what the flow is at the time of the read. Every filter is listed in the Reference ([Management search](../../VERIFICATION_PACKAGE_REFERENCE.md#management-search)). **Boundary** it reads only, sees what the purge and erasures have kept, and names actors: authorize the caller yourself and never serve it to the actor being verified. It is outside eligibility neutrality: for a neutral purpose verified with `TransactionalConsume`, a reserved or consumed status shows that a code existed.

## Boundaries and failure model

Every operation in `Library` ownership refuses to run inside an open transaction (`ActiveTransactionException`); `Consumer` ownership requires one. A deadlock, a snapshot conflict, or a lock wait timeout in a library-owned transaction is a retryable `VerificationInfrastructureException`: treat it as "try again". In `Consumer` ownership a deadlock and a snapshot conflict are the same (the server rolled your whole transaction back; start a new one), but a lock wait timeout rolls back only its statement and leaves your transaction open with its earlier changes, so it reaches you as the original `PDOException`: roll your transaction back yourself before any retry. A key that cannot be used is its subclass `VerificationKeyUnavailableException`: retryable when your key store did not answer, not retryable when the key or version is invalid as configured (throw `VerificationKeyUnavailableException::invalid()` from your provider for a withdrawn, unknown or too-short key). The shipped Redis throttle and cache fail with a non-retryable `VerificationInfrastructureException`, and the throttle fails closed; a replacement throttle's own exception reaches you unchanged. Any other storage error reaches you as the original `PDOException` and a programming error as the original `Error`: they are not renamed and are not outages to retry. None of them is a verification result. All instants come from your clock, which must be one source for the whole application. Qualification, supported platforms and the Host's responsibilities are listed in the Reference ([Qualification and supported platforms](../../VERIFICATION_PACKAGE_REFERENCE.md#qualification-and-supported-platforms), [Security and trust boundaries](../../VERIFICATION_PACKAGE_REFERENCE.md#security-and-trust-boundaries)).

## Running the examples

Point `VERIFICATION_EXAMPLE_DSN`, `VERIFICATION_EXAMPLE_DB_USER` and `VERIFICATION_EXAMPLE_DB_PASSWORD` at a MariaDB 11.4 database and run `php examples/01-issue-and-verify.php`, or `php vendor/maatify/php-verification/examples/01-issue-and-verify.php` in a project that installed the package. Example 5 also needs `predis/predis`, and `VERIFICATION_EXAMPLE_REDIS_HOST` and `VERIFICATION_EXAMPLE_REDIS_PORT` for a scratch Redis. Inside this repository, `composer verify:examples` runs all of them against a disposable database. Each example creates the three tables if they are missing and uses random actor ids. Use a scratch database: example 6 purges the old rows of every actor in it. The examples move a clock of their own where they would otherwise have to wait, and they share [`bootstrap.php`](../../examples/bootstrap.php), which shows the wiring and is not part of the public API.
