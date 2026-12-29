# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [1.0.0-rc.1] - 2026-12-29

The first release candidate. It carries no Stable compatibility commitment. The contract itself is in the [Package Reference](VERIFICATION_PACKAGE_REFERENCE.md).

### Added

- **Verification flows for any actor.** `VerificationServiceInterface` has twelve operations (`startFlow`, `materialize`, `prepareWithoutCode`, `issue`, `verify`, `finalizeConsumption`, `releaseConsumption`, `inspect`, `latestFlow`, `releaseIssuance`, `invalidateAllFor`, `eraseActor`). `VerificationFactory::fromPdo()` builds the service on your PDO connection, and `ActorKeyFactory` applies an optional default actor type.
- **OTP and token codes.** A code is returned only by the call that issues it. The database keeps an HMAC-SHA-256 fingerprint, made with a key that is derived from your versioned master keys (`HashKeyProviderInterface`).
- **Protections decided in the database.** Attempts per flow, a guess budget shared by all flows of a scope, an escalating resend cooldown with a floor, and issuance limits, set by one validated `VerificationPolicy` per actor type and purpose.
- **Two ways to consume a code.** `ImmediateConsume` uses it up in the verification. `TransactionalConsume` reserves it, `finalizeConsumption` makes that final inside your own transaction, and `releaseConsumption` gives it back after a confirmed rollback. A reservation that runs out is never restored.
- **A recovery flow that does not tell the requester whether an account exists.** With an eligibility-neutral policy, `prepareWithoutCode` does the work of `materialize` for the subject that gets no code, and in the outcomes the qualification tests exercise the service answers the two alike; an immediate success does not show in what its reads give other sessions.
- **Reads.** `inspect` returns the live flow, the state of the budget and when a new flow may start. `latestFlow` returns the newest flow after it has ended too.
- **Management search.** `VerificationManagementQueryInterface` (`VerificationFactory::managementFromPdo()`) searches the flows and the scopes of every actor with filters, sorting and the pagination of `maatify/php-persistence`: identity, status, time windows, attempts, live flows and the guess budget. It is read-only and for the operator: its results name actors and it is outside eligibility neutrality.
- **Releasing an undelivered code.** `releaseIssuance` ends an issuance whose delivery is confirmed to have failed.
- **Invalidation, erasure and purge.** `invalidateAllFor` ends the live flows of an actor. `eraseActor` deletes the actor's data and reports the database, the cache and the throttle separately. `PurgeExpiredCodes`, which you schedule, removes old rows in bounded batches and refuses a retention shorter than the windows your policies count over.
- **Transaction ownership.** `startFlow`, `releaseIssuance` and `invalidateAllFor` run in their own transaction or join yours.
- **An optional read cache** for display only: `VerificationReadCacheInterface`, `InMemoryReadCache`, and `ReadCacheConformance` to check a cache of your own.
- **Throttles.** `TableBackedIssuanceThrottle` is the default, `NullThrottle` turns this layer off, and `IssuanceThrottleInterface` takes your own, which `IssuanceThrottleConformance` checks.
- **An optional Redis layer**, unused until you wire it in: `RedisReadCache`, `RedisIssuanceThrottle`, and bridges for `ext-redis` and Predis. The package requires neither client. It is tested with `ext-redis` 6.3.0 and Predis 3.9.0 on Redis 7.4.
- **An exception family** on `maatify/exceptions`, with an HTTP status and whether a retry can help. A storage error that the library cannot classify reaches you as the original `PDOException`.
- **The schema**: three tables in `schema/001_verification_tables.sql` for MariaDB 11.4, the only qualified database. Your own migration process applies the file; the package has no migration runner.
- **Requirements**: PHP `^8.4` (tested on 8.4, 8.5 and 8.6) with `ext-ctype`, `ext-pdo` and `ext-pdo_mysql`; `maatify/exceptions` `^1.0`, `maatify/php-persistence` `^1.1`, `maatify/shared-common` `^1.0` and `psr/log` `^3.0`.
- **Documentation**: the README, the Package Reference, the [Usage Guide](docs/guides/USAGE_GUIDE.md), the [schema notes](schema/README.md), `llms.txt`, and a runnable file in [`examples/`](examples/) for every capability.

[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-verification/releases/tag/v1.0.0-rc.1
