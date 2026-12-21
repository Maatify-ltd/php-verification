# DEC-004 — D17(8): Optional Redis Adapters Shipped In-Package (Dormant, `suggest` Only)

- **Decision ID:** `DEC-004`
- **Title:** D17(8): Optional Redis Adapters Shipped In-Package (Dormant, `suggest` Only)
- **Status:** `ACTIVE`
- **Date:** `2026-12-19`
- **Decision Authority / Deciders:** Owner (after Lead acceptance R3)
- **Scope / Concern:** Redis integration packaging (D17 clause 8)
- **Canonical Contract / Current Owner:** [`docs/design.md`](../design.md) §3.2; [`docs/build-plan.md`](../build-plan.md) P7C
- **Supersedes:** None. It amends the baseline recorded by `DEC-002` by adding clause (8) to D17 (packaging); clauses (1)–(7) of D17 and D10 are unchanged and stay governed by `DEC-002`.
- **Superseded By:** None

---

## Context

D17 as approved in design v21 made Redis an optional capability but left the adapters to a separate package or to consumers. The Owner directed that Redis be a complete optional layer inside the library. Design v22 and build plan v1.3 were reviewed by the Lead over three rounds and accepted (Lead R3) for the Owner's decision on clause (8) only.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> اعتمد. تم موافقة محمد عبدالعليم بشرط عدم إضافة طبقات معقدة.

### English Translation

Approved. Approval given by Mohamed Abdulalim on the condition that no complex layers are added.

### Lead-Recorded Implementation Constraints / Engineering Interpretation

*Not the Owner's verbatim words.* Recorded by the Lead in [issue #1 comment 7866949624](https://github.com/Maatify-ltd/php-verification/issues/1#issuecomment-7866949624) as the concrete reading of the Owner's anti-complexity condition; binding under that condition:

- One small script-execution port, two ready-to-use adapters and thin client bridges only.
- Reuse the existing nullable injection, policy registry, exceptions and engine.
- No generic Redis framework, connection manager, retry manager, extra abstraction hierarchy, new storage subsystem or duplicated verification logic.
- Keep the mandatory history attestation simple and preserve all accepted security and erasure guarantees.

### Owner Confirmation

The Owner's approval was recorded on issue #1 on 2026-12-19 (comment 7866949624), after Lead R3 (comment 7866912013) accepted design v22 and build plan v1.3 for the Owner's decision.

### Effect

- `ErasureScope` is an internal (`@internal`) class of the Redis layer, not a public surface: it carries the operator's attestation of where the adapters may have written and the one erasure script both adapters run, which is how the mandatory history attestation stays simple (the Lead's constraint above).

- The Redis cache and throttle adapters ship in the same package as a dormant optional layer; activation stays the consumer's decision (D17(6)). `composer.json` gains `suggest` entries only; `require` is unchanged.
- This decision approves the design only. Implementation (stage P7C) is a separate authorized task after these documents are accepted and merged.

---

## Rationale

Shipping the Redis adapters in the same package keeps one verified implementation and one release unit instead of a separate package or per-consumer copies, while dormancy and the `suggest`-only dependency keep the database as the single source of truth and keep Redis the consumer's choice. The Owner's anti-complexity condition limits the layer to one port, two adapters and thin bridges.

---

## Consequences

- P7C implements `docs/build-plan.md` section 4A and closes with the Lead's Fresh Full Acceptance, with G6 and G7 kept.
- P8, release candidates, tags and publication remain separately authorized and are not started by this decision.
- Central Standards are not modified.

---

## Boundaries & Non-Goals

This decision does not authorize implementation, a release, a tag, publication or P8, and does not reopen D1–D22 or accepted stages P0–P7.
