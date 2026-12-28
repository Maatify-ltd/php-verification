# DEC-009 — No Cleanup After a Failed Commit in `issue`

- **Decision ID:** `DEC-009`
- **Title:** No Cleanup After a Failed Commit in `issue`
- **Status:** `ACTIVE`
- **Date:** `2026-12-28`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Public contract / transaction failure model
- **Canonical Contract / Current Owner:** [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) (the core engine, Issue)
- **Supersedes:** None. It narrows the best-effort release of design §3.2 (`issue`) to the failures that happen before the commit.
- **Superseded By:** None

---

## Context

`issue` runs two transactions of its own: the start, then the one that stores the code. When the second failed, the engine always tried to end the started flow `released`, in a third transaction on the same connection. It did so after a failed commit too. `maatify/php-persistence`, which runs these transactions, states that a failed or lost commit confirms nothing about the session and is no evidence that the connection can be reused. The conformance inventory of [issue #51](https://github.com/Maatify-ltd/php-verification/issues/51) raised the conflict and left it to the Owner.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

The proposal on issue #51, drafted by the Lead:

> **فشل الـcommit داخل `issue()`:** تنفّذ المكتبة تنظيفًا على الاتصال نفسه، ومرجع `php-persistence` يقول إن الفشل ليس دليلًا على صلاحية الاتصال لإعادة الاستخدام. الاقتراح: ترك الدورة تنتهي وحدها في هذه الحالة.

The Owner's approval of the three proposals:

> نفّذ اقتراحاتك: أسجل الاقتراحات الثلاثة كقراراتك وأنفذها في PR جديد، من غير دمج

### English Translation

> **A failed commit inside `issue()`:** the library cleans up on the same connection, while the `php-persistence` reference says that the failure is no evidence that the connection can be reused. The proposal: let the flow end by itself in this case.

> Carry out your proposals: I record the three proposals as your decisions and implement them in a new pull request, without merging.

### Owner Confirmation

The approval was given on 2026-12-28 and recorded on issue #51 (comment 8153248590).

### Mechanism

The engine knows that the work of the second transaction finished and only its commit was left. If the call fails from there on, `issue` rethrows the failure, logs a warning with the flow id and the class of the failure, and releases nothing. A failure before the commit is handled as before.

---

## Rationale

The release was never a guarantee: it was documented as best effort, with a flow that stays `open` until it expires as its fallback. That fallback is safe, because an `open` flow without a code accepts nothing. Releasing it on a connection in an unknown state gains one shorter wait and risks work on a session nobody has vouched for.

The library works on the one connection it is given, so there is no other connection to clean up on.

---

## Consequences

- After a failed commit the flow is what the database holds: `active` with its code if the commit went through, as before, or `open` without a code if it did not. The second case used to end `released` when the cleanup succeeded.
- Such an `open` flow counts toward the cooldown ladder as well as the floor, so the next wait may be one step longer, and `OnlyIfNoActive` finds it live until it expires. `ReplaceActive` replaces it once the wait is over.
- No signature, result or exception changes. Every state a caller can meet was already documented for a failed `issue`, so the change is classified as non-breaking under the Public Contract Evolution Standard §4.

---

## Boundaries & Non-Goals

It covers the release that `issue` performs. It does not change the rollback that `maatify/php-persistence` attempts after a failed commit, or the plain read that finds the actor whose cached views are dropped when a read cache is configured: that read writes nothing, its failure is logged and ignored, and a commit whose outcome is unknown must still drop the views.

The connection stays the consumer's: after a failed commit the consumer decides whether to replace it. This record authorizes no merge, qualification or release.
