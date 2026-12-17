# Package Reference — maatify/php-verification

> **Status: structural.** This reference fixes the shape and the authority of the contract. It states no API, method signature, schema column or behavior that does not exist yet. Each section below is filled by the stage named in it, and only then does it become a supported contract.

## Scope

A reusable PHP library for one-time verification flows built on a generic actor model `(actor_type, actor_id)`. It is a standalone Composer package and has no Host dependency. The approved design baseline is [`docs/design.md`](docs/design.md); it is a design, not a published contract.

## Contract status

| Area | State | Filled by |
|---|---|---|
| Public API (operations, DTOs, enums, exceptions) | Not defined | P1 (public contract, interface freeze at G1) |
| Schema (`schema/`: three tables, constraints, collation) | Not defined | P2 |
| Behavior (flows, cooldown ladder, guess budget, consume modes) | Not implemented | P3–P5 |
| Optional Redis read cache | Not implemented | P6 |
| Runtime security and Host responsibilities | Not defined | P7 |

## Requirements

- PHP `^8.4`; `ext-pdo` and `ext-pdo_mysql`.
- Primary database: MariaDB 11.4 (verified in CI as an environment capability).
- Declared dependencies: `maatify/php-persistence`, `maatify/shared-common`, `maatify/exceptions`, `psr/log`. None is consumed by package code yet.

## Distribution

The distributed archive excludes repository-only governance assets (`AGENTS.md`, `.agents/`, `.claude/`, `docs/php-engineering-standards/`, `docs/decisions/`) through `.gitattributes`. Retained documentation links to them only through absolute repository URLs.

## Security and trust boundaries

To be written with the contract (P1) and qualified in P7. Until then the package offers no supported behavior to rely on, and nothing here is a security guarantee.
