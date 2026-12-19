# DEC-004 — D17(8): Optional Redis Adapters Shipped In-Package (Dormant, `suggest` Only)

- **Decision ID:** `DEC-004`
- **Title:** D17(8): Optional Redis Adapters Shipped In-Package (Dormant, `suggest` Only)
- **Status:** `ACTIVE`
- **Date:** `2026-12-19`
- **Decision Authority / Deciders:** Owner (after Lead acceptance R3)
- **Scope / Concern:** Redis integration packaging (D17 clause 8)
- **Canonical Contract / Current Owner:** [`docs/design.md`](../design.md) §3.2; [`docs/build-plan.md`](../build-plan.md) P7C
- **Supersedes:** None (adds clause (8) to D17; clauses (1)–(7) and D10 are unchanged)
- **Superseded By:** None

---

## Context

D17 as approved in design v21 made Redis an optional capability but left the adapters to a separate package or to consumers. The Owner directed that Redis be a complete optional layer inside the library. Design v22 and build plan v1.3 were reviewed by the Lead over three rounds and accepted (Lead R3) for the Owner's decision on clause (8) only.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> اعتمد D17(8) وتصميم v22 وخطة v1.3 (بعد قبول Lead R3)، بشرط عدم وجود طبقات غير ضرورية أو معقدة: منفذ تنفيذ سكربتات صغير واحد، وadapterان جاهزان، وbridges رقيقة للعملاء فقط؛ مع إعادة استخدام الحقن الاختياري القائم وسجل السياسات والاستثناءات والمحرك؛ بلا إطار Redis عام ولا مدير اتصالات ولا مدير إعادة محاولة ولا تسلسل تجريدات إضافي ولا نظام تخزين جديد ولا تكرار لمنطق التحقق. إقرار التاريخ الإلزامي يبقى بسيطًا مع الحفاظ على كل ضمانات الأمان والمحو المعتمدة.

### English Translation

The Owner approves D17(8), design v22 and build plan v1.3 (after Lead R3), on the binding condition of no unnecessary or complex layers: one small script-execution port, two ready-to-use adapters and thin client bridges only; reuse the existing nullable injection, policy registry, exceptions and engine; no generic Redis framework, connection manager, retry manager, extra abstraction hierarchy, new storage subsystem or duplicated verification logic. The mandatory history attestation stays simple and every accepted security and erasure guarantee is preserved.

### Owner Confirmation

The Owner approved this decision on issue #1 on 2026-12-19 (comment 7866949624), after Lead R3 (comment 7866912013) accepted design v22 and build plan v1.3 for the Owner's decision.

### Effect

- The Redis cache and throttle adapters ship in the same package as a dormant optional layer; activation stays the consumer's decision (D17(6)). `composer.json` gains `suggest` entries only; `require` is unchanged.
- This decision approves the design only. Implementation (stage P7C) is a separate authorized task after these documents are accepted and merged.

---

## Consequences

- P7C implements `docs/build-plan.md` section 4A and closes with the Lead's Fresh Full Acceptance, with G6 and G7 kept.
- P8, release candidates, tags and publication remain separately authorized and are not started by this decision.
- Central Standards are not modified.

---

## Boundaries & Non-Goals

This decision does not authorize implementation, a release, a tag, publication or P8, and does not reopen D1–D22 or accepted stages P0–P7.
