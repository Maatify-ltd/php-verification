# DEC-010 — The Package Reference Is the Only Owner of the Public Contract

- **Decision ID:** `DEC-010`
- **Title:** The Package Reference Is the Only Owner of the Public Contract
- **Status:** `ACTIVE`
- **Date:** `2026-12-28`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Documentation ownership / public contract
- **Canonical Contract / Current Owner:** [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md)
- **Supersedes:** None. `DEC-002` stays as it is: `docs/design.md` remains the approved design baseline.
- **Superseded By:** None

---

## Context

The Package Reference calls itself the authority for the declared contract and calls the design a record, not an API reference. The Decision Index named both files as owners of the public surfaces, and `docs/design.md` called its own section the only reference for the contract of the Redis layer. The Documentation Lifecycle Standard asks for one canonical owner per concern. The conformance inventory of [issue #51](https://github.com/Maatify-ltd/php-verification/issues/51) raised it and left the choice to the Owner.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

The proposal on issue #51, drafted by the Lead:

> **مالك العقد العام:** فهرس القرارات يسمّي الـPackage Reference و`docs/design.md` معًا، والمعيار يطلب مالكًا واحدًا. الاقتراح: الـPackage Reference وحده.

The Owner's approval of the three proposals:

> نفّذ اقتراحاتك: أسجل الاقتراحات الثلاثة كقراراتك وأنفذها في PR جديد، من غير دمج

### English Translation

> **The owner of the public contract:** the Decision Index names the Package Reference and `docs/design.md` together, while the Standard asks for one owner. The proposal: the Package Reference alone.

> Carry out your proposals: I record the three proposals as your decisions and implement them in a new pull request, without merging.

### Owner Confirmation

The approval was given on 2026-12-28 and recorded on issue #51 (comment 8153248590).

---

## Rationale

A consumer reads the Package Reference, which is written for that purpose and shipped with the package; the design is excluded from the distributed archive. An owner the consumer never receives cannot settle what the consumer may rely on.

---

## Consequences

- Where the two files differ about the public contract, the Package Reference decides and the design is corrected.
- `docs/design.md` keeps the reasons, the approved decisions D1–D22 and the internal invariants, such as the Redis key layout and script rules.
- A public guarantee or a rule a consumer must follow belongs in the Package Reference even when the design explains it. The rules found missing when this record was written are added with it: how to declare the `history` of a Redis adapter (`maxTtlSeconds`, removed purposes, a key that contradicts the declaration) and what to do when an adapter is removed; stopping `startFlow` and `verify` before an erasure, or before an invalidation that must be complete; and ids that are unique only within a tenant.
- The DocBlocks of the public types state the same contract symbol by symbol and must agree with the Package Reference.
- The Decision Index names the current owner. The records of `DEC-006` to `DEC-008` keep their text; the design sections they name are where their rationale is.

---

## Boundaries & Non-Goals

It changes no behaviour, signature or guarantee, and it does not reopen D1–D22. `schema/` stays the owner of the persistence contract, and `composer.json` and the CI workflow of the platform matrix. This record authorizes no merge, qualification or release.
