<div align="center">

# maatify/php-verification

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status](https://img.shields.io/badge/Status-Development-blue)](README.md)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-8892BF)](composer.json)
[![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE)
[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)

[![Usage Guide](https://img.shields.io/badge/Docs-Usage_Guide-blue)](docs/guides/USAGE_GUIDE.md)
[![Examples](https://img.shields.io/badge/Docs-Examples-blue)](examples/)
[![Package Reference](https://img.shields.io/badge/Docs-Package_Reference-blue)](VERIFICATION_PACKAGE_REFERENCE.md)
[![Changelog](https://img.shields.io/badge/Docs-Changelog-blue)](CHANGELOG.md)
[![Security](https://img.shields.io/badge/Docs-Security-blue)](SECURITY.md)
[![Contributing](https://img.shields.io/badge/Docs-Contributing-blue)](CONTRIBUTING.md)

One-time verification flows (OTP and tokens) for any actor, with retry limits, cooldowns and a shared guess budget enforced against MariaDB.

</div>

---

> **Unreleased.** This package is in development: no version is published, there is no supported release line and no compatibility commitment.

## Package Summary

A standalone Composer library that issues short-lived one-time codes to a generic actor `(actor_type, actor_id)` and verifies them once. The database is the only source of truth: the library takes a row lock per scope, stores only a keyed fingerprint of each code, and makes every decision with the clock you inject. It does not deliver codes, know whether an account exists, or depend on any framework or Host code.

## Key Features

- Issue and verify OTP or token codes, with per-flow attempts, a shared per-scope guess budget and an escalating resend cooldown with a floor.
- Two ways to consume a code: immediately, or reserved and finalized inside your own database transaction.
- An eligibility-neutral recovery flow: for the outcomes the qualification tests exercise (results, views, counters, cooldown, refusals), a subject with an account and one without receive the same answers from the library, and `prepareWithoutCode` does the work of issuing for the one that gets no code. Responses, delivery and timing at the Host are the Host's to keep neutral.
- Invalidation, erasure and a bounded purge of expired rows.
- An optional read cache for display only (a conformance suite and an in-memory implementation ship), and an optional Redis layer (a read cache, an issuance throttle and two thin client bridges) that is dormant unless you wire it in.
- A single time source (your `ClockInterface`), secrets that never reach logs or serialization, and failures that fail closed.

## Requirements

- PHP `^8.4` with `ext-ctype`, `ext-pdo` and `ext-pdo_mysql`. Verified minors: 8.4 (lowest and latest dependencies), 8.5 and 8.6.
- MariaDB 11.4. It is the only qualified database; MySQL, other MariaDB versions and other engines are not supported.
- Installed with Composer: `maatify/exceptions`, `maatify/php-persistence`, `maatify/shared-common` and `psr/log`.
- Optional: `ext-redis` or `predis/predis` only if you use the Redis layer; the package does not require either (this repository lists both in `require-dev` to test the layer, which is a development requirement only).
- You provide a PDO connection in exception mode, HMAC master keys (at least 32 random bytes, versioned), a clock, and the schema applied from `schema/001_verification_tables.sql`.

## Installation

Not published yet, so there is no install command to run. Once a release exists it will be installed from Composer like any dependency, and the schema is applied by your own migration process.

## Quick Usage

```php
$service = VerificationFactory::fromPdo($pdo, new VerificationPolicyRegistry([$policy]), $keys, $clock);

$outcome = $service->issue($actor, $purpose);   // IssuedDTO, CooldownActiveDTO or AlreadyActiveDTO

if ($outcome instanceof IssuedDTO) {
    // deliver $outcome->code->reveal() yourself; reveal() returns the same code on every call on this object
} elseif ($outcome instanceof CooldownActiveDTO) {
    // too soon: retry after $outcome->retryAfterSeconds
} else {
    // AlreadyActiveDTO: a live flow exists, nothing new was issued
}

$service->verify($actor, $purpose, $typedCode); // VerificationSuccessDTO; a refusal is a library exception
```

The [Usage Guide](docs/guides/USAGE_GUIDE.md) walks through each capability, and every walkthrough has a runnable file in [`examples/`](examples/).

## Public Runtime API

`Maatify\Verification\`: the service contract `VerificationServiceInterface` and its implementation `Service\CoreVerificationService`, created through `Factory\VerificationFactory::fromPdo()` (twelve operations: `startFlow`, `materialize`, `prepareWithoutCode`, `issue`, `verify`, `finalizeConsumption`, `releaseConsumption`, `inspect`, `latestFlow`, `releaseIssuance`, `invalidateAllFor`, `eraseActor`); `Service\PurgeExpiredCodes` (`VerificationFactory::purgeFromPdo()`); `Factory\ActorKeyFactory`; the value types (`ActorKey`, `ActorType`, `VerificationPurpose`, `FlowId`, `ReadToken`), `Config\VerificationPolicy` and its registry; the results (`IssuedDTO`, `StartedDTO`, `CooldownActiveDTO`, `AlreadyActiveDTO`, `VerificationSuccessDTO`, `IssuedCode`, `ConsumeReservation`, `FlowViewDTO`, `LiveFlowDTO`, `LatestFlowDTO` and the reports `InvalidationReportDTO`, `ErasureReportDTO`, `PurgeReportDTO`); the extension points (`IssuanceThrottleInterface`, `ErasableIssuanceThrottleInterface`, `HashKeyProviderInterface`, `VerificationReadCacheInterface`, `CacheInvalidationHandleInterface`) and the conformance suites `Contract\Conformance\ReadCacheConformance` and `IssuanceThrottleConformance`; the shipped adapters `Adapter\NullThrottle`, `Adapter\Pdo\TableBackedIssuanceThrottle`, `Adapter\Memory\InMemoryReadCache` and the optional `Adapter\Redis\` layer (`RedisReadCache`, `RedisIssuanceThrottle`, `ScriptClientInterface` and two client bridges); and the exception family under `maatify/exceptions`. The complete inventory and the contract are in the [Package Reference](VERIFICATION_PACKAGE_REFERENCE.md).

## Schema

Three tables (`verification_codes`, `verification_scopes`, `verification_issuance_ledger`, with the `maa_verification_` physical prefix) are created by [`schema/001_verification_tables.sql`](schema/001_verification_tables.sql), verified on MariaDB 11.4 only. Your own migration process applies the file once, outside any transaction; the package ships no migration runner. The logical names, states and constraints are in [`schema/README.md`](schema/README.md).

## Critical Runtime Behavior

`startFlow`, `issue`, `verify`, `materialize`, `prepareWithoutCode`, `releaseIssuance`, `invalidateAllFor`, `eraseActor` and the purge's first step (ending flows past their time) run in short transactions that lock the scope row first, so one scope is serialized across them. Deleting ended flows and their codes does not: it locks their ledger rows and then their code rows with `SKIP LOCKED`, without the scope lock. Deleting idle scopes locks the scope rows themselves, with `SKIP LOCKED`, and checks them again under that lock. Four operations deliberately do not either: `inspect` and `latestFlow` only read (they never write and never create a scope); `finalizeConsumption` is one conditional statement on the flow's row inside your own transaction, which is why a budget reset is left pending and applied by the next operation that holds the scope lock; and `releaseConsumption` locks only that flow's row, with `SKIP LOCKED`, so it never waits for a row a consumer still holds. A wrong code for a live flow (`open` or `active`) costs that flow an attempt and the shared budget one failure; a refusal without such a flow (no live flow, an expired flow, a flow whose attempts are used up, a flow reserved for consumption) costs the budget only; and once the budget is exhausted a verification is refused before any comparison, with nothing more charged. The code is delivered only in the result that issues it (`issue` or `materialize`; `IssuedCode::reveal()` returns the same value on every call on that object; whether the code can still be used is decided by the database, where a flow is consumed once), and only its HMAC fingerprint is stored. With `Library` ownership an operation refuses to run inside an open transaction; with `Consumer` ownership it requires one.

## Exception and Error Propagation

Every refusal of a verification is an exception from the library's hierarchy (wrong, used, expired, exhausted, rate limited), carrying an HTTP status and, where it applies, `retryAfterSeconds`. A deadlock, or a lock wait timeout in a library-owned transaction, is a retryable `VerificationInfrastructureException` (inside your own transaction a lock wait timeout rolls back only its statement, so it reaches you as the original `PDOException` and you roll your transaction back); a key that cannot be used is its subclass `VerificationKeyUnavailableException`: retryable when the key store did not answer, not retryable when the key or version is invalid as configured (withdrawn, unknown, too short), since a rerun cannot fix that. The shipped Redis throttle and cache fail with a non-retryable `VerificationInfrastructureException` (a failed command or a reply the library does not accept), and the throttle fails closed. A replacement throttle's own exception is not renamed or reclassified: it reaches you as it is (retryable or not, inside the library's family or not), and nothing is started. Nothing the library cannot classify is renamed: any other storage error reaches you as the original `PDOException`, and a programming error as the original `Error`. Never read any of these as a verification result. Cooldown and "already active" are results, not exceptions. An exception does not by itself tell what happened to a transaction, `VerificationInternalException` included (it can be raised before any transaction, inside one, or after a commit): the library rolls back only a transaction it began, and with `Consumer` ownership it never rolls yours back, so on any exception you roll your transaction back yourself. A `maxDeadlockRetries` outside 0 to 3 makes `VerificationFactory::fromPdo()` and `purgeFromPdo()` throw the persistence package's `InvalidTransactionConfigurationException`, unwrapped.

## Security and Trust Boundaries

A raw code or key never reaches a log, a message or a serialization; the fingerprint comparison uses `hash_equals` (constant-time equality of the two fingerprints, not a guarantee about the timing of a whole request); the cache and the throttle backend never decide. The Host owns key management, delivery, account-existence decisions, sharing one transaction with `finalizeConsumption`, dropping the cache after its own commits, scheduling the purge and keeping its own responses neutral. See [Security and trust boundaries](VERIFICATION_PACKAGE_REFERENCE.md#security-and-trust-boundaries) and [Qualification and supported platforms](VERIFICATION_PACKAGE_REFERENCE.md#qualification-and-supported-platforms).

## Examples

[`examples/`](examples/) holds runnable examples (issue, resend and verify, an eligibility-neutral recovery flow, consuming in your own transaction, the read cache, the optional Redis layer, releasing an undelivered code and the purge, a link with a token). They use the public API and the production autoloader; `composer verify:examples` runs them against a disposable database.

## Documentation

- [Usage Guide](docs/guides/USAGE_GUIDE.md): workflows and boundaries.
- [Package Reference](VERIFICATION_PACKAGE_REFERENCE.md): the canonical contract and API inventory.
- [Changelog](CHANGELOG.md) and [Security policy](SECURITY.md).
- [Design](https://github.com/Maatify-ltd/php-verification/blob/main/docs/design.md) and [build plan](https://github.com/Maatify-ltd/php-verification/blob/main/docs/build-plan.md): the rationale and the staged plan.

## Quality Status

PHPStan level max on the resolved dependency graph, Unit and Integration suites on MariaDB 11.4 (twice per run, with a residue check), a Consumer Verification Harness from two clean states, an examples smoke run, and the qualification gates listed in the Package Reference (eligibility neutrality with a timing distribution, a single time source, the dependency boundary). All of these run in CI on PHP 8.4 (lowest and latest dependencies), 8.5 and 8.6. The PER-CS formatting check and the distributed-archive check run once, on PHP 8.4.

## Development and Testing

- **Governance:** [`AGENTS.md`](https://github.com/Maatify-ltd/php-verification/blob/main/AGENTS.md), [Standards Manifest](https://github.com/Maatify-ltd/php-verification/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md), [Decision Index](https://github.com/Maatify-ltd/php-verification/blob/main/docs/decisions/DECISIONS_INDEX.md).
- **Local commands** (from a full Git checkout; `composer.lock` is not committed):

| Command | What it checks | In CI |
|---|---|---|
| `php scripts/verify-php-interpreter.php [minor]` | The running PHP is a final release (no prerelease) of the requested minor, before Composer | quality, tests |
| `composer validate --strict` | `composer.json` | quality, tests |
| `composer update --no-interaction --prefer-dist --no-progress` (after `composer config --unset platform.php`) | The latest compatible dependencies on the actual PHP | quality, tests (latest) |
| `composer update --prefer-lowest --prefer-stable --no-interaction --prefer-dist --no-progress` | The lowest supported dependencies, resolved on the 8.4.0 platform that `composer.json` sets (`config.platform.php`) | tests (lowest) |
| `composer check-platform-reqs` | Platform requirements of the resolved tree | quality, tests |
| `composer audit --no-interaction --abandoned=fail` | Known advisories and abandoned packages | quality, tests |
| `composer check:static` | PHP constraint, syntax (src, tests, scripts, examples, tool config, governance helper), whitespace and line endings, strict PSR-4 autoloading, PHPStan max, PER-CS format | quality |
| `composer analyse` | PHPStan max on the resolved tree | tests |
| `composer test:unit` | Unit tests, including standards adoption, decision records, the clock scan and the dependency boundary | tests |
| `composer test:integration` | Real MariaDB 11.4 and Redis 7.4 through Docker Compose, twice, with a residue check | tests |
| `composer verify:consumer` | Consumer Verification Harness from two clean states, installing what `git archive` ships: the public workflow, reservation consumption, invalidation, read cache, erasure, purge and a two-process race | tests |
| `composer verify:examples` | Every example against a disposable database | tests |
| `composer verify:archive` | The tree `git archive` ships: consumer files present, no development asset, and the Unit suite passes inside the installed archive | quality |
| `composer verify:composer-capability` (runs `scripts/verify-composer-capability.sh`) | The installed Composer is 2.10.0 or newer, which the dependency-policy gate needs | quality, tests |
| `scripts/lint-workflows.sh .github/workflows` | Workflow files | workflow-lint |

**Local requirements.** `composer test:integration`, `composer verify:consumer` and `composer verify:examples` need Docker with the Compose plugin and `openssl` (they start and remove a disposable MariaDB 11.4 and Redis 7.4). The Redis layer's tests need `ext-redis` (pinned `6.3.0` in CI); without it run `composer install --ignore-platform-req=ext-redis` and expect those tests to fail. See [CONTRIBUTING.md](CONTRIBUTING.md#development-prerequisites).

## License

This package is proprietary. Under the terms on this branch, obtain written
authorization from Maatify Ltd. before use, subject to the exceptions in
[LICENSE](LICENSE). Request a free written license from [support@maatify.dev](mailto:support@maatify.dev).
Include your organization name, if applicable, and an email address for
security advisories and critical update notices. Maatify Ltd. uses these details
to administer licenses and send those notices. Published versions carry their
own license file.

## Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>
