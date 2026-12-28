# DEC-002 — Design Basis D1–D22 Approved for Building, Not for Publication

- **Decision ID:** `DEC-002`
- **Title:** Design Basis D1–D22 Approved for Building, Not for Publication
- **Status:** `ACTIVE`
- **Date:** `2026-12-17`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Design baseline / build authorization
- **Canonical Contract / Current Owner:** [`docs/design.md`](../design.md); [`docs/build-plan.md`](../build-plan.md)
- **Supersedes:** None
- **Superseded By:** None
- **Amended By:** `DEC-004` (adds clause (8) to D17 only); `DEC-011` (the `CHECK` clause of D4 only)

---

## Context

The design of the library (decisions D1–D22) went through successive external reviews and owner decisions before any repository existed. The Owner decided whether building may start and what remains unproven.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> اعتمد الاتجاه المعماري والقرارات D1–D22 كأساس لبدء البناء.
> ... اعتماد التصميم للبناء لا يعني اعتماد التنفيذ للنشر.

### English Translation

> Approve the architectural direction and decisions D1–D22 as the basis for starting the build. ... Approving the design for building does not mean approving the implementation for publication.

### Owner Confirmation

The Owner stated this in the working session of 2026-12-17. The same message directed that no further pre-build experiments or parallel prototypes be produced, and that unproven guarantees move into the build and qualification plan.

---

## Rationale

The design had passed successive external reviews, so further pre-build prototypes would only delay the build. Approving the design as the build basis, while keeping publication a separate decision, lets building start without treating unproven guarantees as proven: those are proven on the library code at the gates of the build plan.

---

## Consequences

- Decisions D1–D22 in `docs/design.md` are the build baseline and are not reopened without a new Owner decision.
- Guarantees not yet proven (notably the `TransactionalConsume` mechanism, neutrality D15 and cache parity D17) are proven on the library code at the gates of `docs/build-plan.md`.
- No release candidate, tag or publication occurs without a separate explicit authorization.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication or version numbers, and it does not change a runtime contract by itself.
