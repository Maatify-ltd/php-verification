# DEC-006 — Independent Read of the Newest Flow of a Scope

- **Decision ID:** `DEC-006`
- **Title:** Independent Read of the Newest Flow of a Scope
- **Status:** `ACTIVE`
- **Date:** `2026-12-22`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Public contract / state reads
- **Canonical Contract / Current Owner:** [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) (`latestFlow`, `LatestFlowDTO`); [`docs/design.md`](../design.md) §3.2 and §3.10
- **Supersedes:** None. It adds one operation and changes none of D1–D22.
- **Superseded By:** None

---

## Context

`inspect` shows live flows only, so a flow disappears from it the moment it ends, and its `exhausted` field is the scope's shared guess budget. A consumer could therefore not tell that a flow used all of its own attempts: inferring it from the flow's absence is wrong because consumption ends a flow too, and asking `verify` charges the budget. The need is general, so it belongs in the library under D13. [Issue #45](https://github.com/Maatify-ltd/php-verification/issues/45) compared two options: (a) an independent read, always from the database; (b) widening `FlowViewDTO`, which would change a pinned contract and what the read cache stores, and mix a display read with a read that feeds a protection key.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> اعتمد المالك إدراج القدرتين ضمن نطاق المكتبة وفصلهما في طلبَي سحب.
> ... اعتمد الخيار أ. عملية مستقلة تقرأ من قاعدة البيانات مباشرة بلقطة متسقة لنطاق الهوية والغرض، دون تغيير `inspect` أو `FlowViewDTO` أو الكاش.

### English Translation

> The Owner approved including both capabilities in the scope of the library and separating them into two pull requests. ... Option (a) is adopted: an independent operation that reads directly from the database in a consistent snapshot of the identity and purpose scope, without changing `inspect`, `FlowViewDTO` or the cache.

### Owner Confirmation

The approval and the assignment were recorded on issue #45 on 2026-12-22 (comment 7947004971), which is the source of the text above. This record covers the first capability, the read. The second, neutral preparation, has no approved mechanism yet and is not decided here.

---

## Rationale

A separate operation leaves the display view, its JSON and the cached entries as they are, and is always fresh, so the flow id it returns can be bound to a protection key as D17 requires. The scope already points at its newest flow (`latest_flow_id`), and that pointer survives the deletion of the flow's row, so the read can answer "none on record" instead of presenting an older flow as the newest. No storage change is needed.

---

## Consequences

- `latestFlow(ActorKey, VerificationPurpose): ?LatestFlowDTO` returns the newest flow's id, start, expiry, attempts remaining, whether it is live by the rules of `inspect`, and whether its own attempts ran out.
- It is one statement, therefore one snapshot; it takes no lock, writes nothing, charges nothing and never uses the read cache.
- It reveals neither the existence of a code or of a reservation, nor why a flow ended. It grants nothing: state decides validity (D14), and only `verify` accepts a code.
- It returns `null` when the scope has no flow or its newest one was deleted by the purge or by erasure. How long an ended flow stays readable is the retention the consumer gives the purge.
- `latest_flow_id` stays an ordering pointer and is still not a validity criterion.

---

## Boundaries & Non-Goals

This decision does not change `inspect`, `FlowViewDTO`, the read cache, issuing, verification, the protection policies, the purge or the schema. It does not decide neutral preparation, and it authorizes no merge, qualification or release.
