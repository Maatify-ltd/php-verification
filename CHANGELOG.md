# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

Staged build. The public contract is declared (interfaces and types only); no engine, schema DDL or release exists yet.

### Added

- Pinned engineering Standards adoption, governance assets, Decision Index and the design and build-plan documents.
- Package skeleton: `composer.json` (dependencies declared; only `maatify/exceptions` is consumed, by the contract's exceptions), PHPStan level max, PHP-CS-Fixer (`@PER-CS3x0`), PHPUnit Unit suite, a vendor-independent PHP runtime security guard, and a standalone CI workflow.
- Public contract (P1): `VerificationServiceInterface` with the ten operations, `IssuanceThrottleInterface`, `ErasableIssuanceThrottleInterface`, `VerificationReadCacheInterface`, `HashKeyProviderInterface`, value objects (`ActorType`, `ActorKey`, `VerificationPurpose`, `FlowId`), `VerificationPolicy` and its registry, semantic results, enums and the exception family built on `maatify/exceptions`. Declared and pinned by tests; no implementation. Logical schema names and the `consume_unconfirmed` state are reconciled in `schema/README.md` without DDL.
- Integration environment qualification on MariaDB 11.4 through Docker Compose, a Consumer Verification Harness (two clean states, installation boundary at that stage), and `schema/` structure. No DDL exists yet.
