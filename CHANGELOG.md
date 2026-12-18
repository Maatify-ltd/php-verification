# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

Staged build. The public contract is declared, the schema DDL is verified on MariaDB 11.4, and the core engine in `ImmediateConsume` mode is implemented. The remaining operations, `TransactionalConsume` and the read cache are not; no release exists.

### Added

- Pinned engineering Standards adoption, governance assets, Decision Index and the design and build-plan documents.
- Package skeleton: `composer.json` (dependencies declared; at that stage only `maatify/exceptions` was consumed, by the contract's exceptions), PHPStan level max, PHP-CS-Fixer (`@PER-CS3x0`), PHPUnit Unit suite, a vendor-independent PHP runtime security guard, and a standalone CI workflow.
- Public contract (P1): `VerificationServiceInterface` with the ten operations, `IssuanceThrottleInterface`, `ErasableIssuanceThrottleInterface`, `VerificationReadCacheInterface`, `HashKeyProviderInterface`, value objects (`ActorType`, `ActorKey`, `VerificationPurpose`, `FlowId`), `VerificationPolicy` and its registry, semantic results, enums and the exception family built on `maatify/exceptions`. Declared and pinned by tests; no implementation. Logical schema names and the `consume_unconfirmed` state are reconciled in `schema/README.md` without DDL.
- Schema (P2): `schema/001_verification_tables.sql` with the three tables, byte-exact identity columns and the lifecycle `CHECK` and unique constraints, each proven rejected and accepted on MariaDB 11.4; internal named-SQL repositories (`src/Persistence/`) for scopes, flows and codes. No engine existed at that stage.
- Core engine (P3): `CoreVerificationService` with `startFlow`, `materialize`, `issue`, `verify`, `inspect` and `releaseIssuance` in `ImmediateConsume` mode; HMAC-SHA-256 fingerprints over a length-prefixed frame with HKDF-derived keys and key versions (`CodeFingerprinter`, `CodeGenerator`); the escalating cooldown ladder with its floor (`Cooldown`); the shared guess budget with in-transaction reset (`GuessBudget`); `TableBackedIssuanceThrottle` and `NullThrottle`. Consumes `maatify/php-persistence`, `maatify/shared-common` and `psr/log`. `releaseIssuance` accepts only a genuine issuance: its raw code must re-derive the stored fingerprint (stored kind and key version), so a copied fingerprint alone releases nothing. Proven by Unit and Integration tests (including real multi-process concurrency for Issue x Issue, Issue x Verify, Verify x Verify, Release x Verify and Materialize x Start, and fault-injected unknown commit outcomes of the issue's second stage), a Consumer Verification Harness workflow and mutation checks. `FlowRepository::chargeAttempt` now also charges an `open` flow (a flow without a code yet), per the design's failure table.
- Integration environment qualification on MariaDB 11.4 through Docker Compose, a Consumer Verification Harness (two clean states, installation boundary at that stage), and `schema/` structure. (No DDL existed at that stage.)
