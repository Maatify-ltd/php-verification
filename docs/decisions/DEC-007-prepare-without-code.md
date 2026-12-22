# DEC-007 — Preparing a Flow Without a Code

- **Decision ID:** `DEC-007`
- **Title:** Preparing a Flow Without a Code
- **Status:** `ACTIVE`
- **Date:** `2026-12-22`
- **Decision Authority / Deciders:** Owner (principle and authorization); Lead (mechanism)
- **Scope / Concern:** Public contract / eligibility neutrality
- **Canonical Contract / Current Owner:** [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) (`prepareWithoutCode`); [`docs/design.md`](../design.md) §3.2, §3.7 and §3.11
- **Supersedes:** None. It completes D15 and changes none of D1–D22.
- **Superseded By:** None

---

## Context

In an eligibility-neutral flow the consumer issued a code for one subject and did nothing in the library for the other. The answers were the same, but the preparation was not: one subject's flow took the scope lock, asked for a key and wrote, and a `verify` that arrived meanwhile waited, while the other's never did. The library had no operation that did the same work without issuing a code. Storing a random fingerprint on an `active` flow was considered and rejected: such a flow would accept a match, however unlikely, and consume, reserve or reset the budget. [Issue #45](https://github.com/Maatify-ltd/php-verification/issues/45) records the study.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> اعتمد المالك مبدأ التجهيز بلا كود دون معرفة سبب القرار أو أهلية الحساب.

> بعد دمج #46، فوّض المالك تنفيذ الفجوة الثانية وفق قرار القيادة والاقتراح المعدل.

The mechanism, as the Lead settled it:

> الأمر المستقل `prepareWithoutCode(FlowId): void` يحفظ عقد `materialize(): IssuedCode`. يشترك الأمران في مسار تجهيز داخلي واحد. لا تتلقى المكتبة سبب القرار أو حالة الحساب.

### English Translation

> The Owner approved the principle of preparing without a code, without knowledge of the reason for the decision or of the account's eligibility.

> After #46 was merged, the Owner authorized the implementation of the second gap according to the Lead's decision and the revised proposal.

> The separate command `prepareWithoutCode(FlowId): void` preserves the contract of `materialize(): IssuedCode`. Both commands share one internal preparation path. The library does not receive the reason for the decision or the state of the account.

### Owner Confirmation

Recorded on issue #45 on 2026-12-22: the principle in comment 7947004971, the mechanism in comment 7947685787, and the authorization to implement it in comment 7948120651, which are the sources of the texts above.

---

## Rationale

The refusal comes from the flow's state. A flow prepared without a code stays `open` with `code_id` `NULL`, and only the stored code of an `active` flow is accepted, reserved, consumed or allowed to reset the budget. The database already forbids an `open` flow to link a code. "Prepared" is the existence of the row bound to the flow, checked under the scope lock by both commands and backed by the unique key on `flow_id`. The random value makes the comparison real work; nothing depends on it never matching.

---

## Consequences

- `prepareWithoutCode(FlowId): void` is the twelfth operation; an implementation of `VerificationServiceInterface` of your own must add it.
- A flow is prepared at most once by either command. A repeat of either is refused with `FlowAlreadyMaterializedException`, which does not say which one ran, while the prepared flow is live or after its code was used or its issuance released; once the flow was replaced, invalidated, exhausted, recorded as expired or deleted, the exception of that state comes first.
- Both commands take the same lock, ask for the same keys and send the same number of statements; a refused `verify` compares under the key version stored at preparation for both, so a rotation or an unavailable old key treats them alike.
- `materialize`, `startFlow`, the attempts, the budget, the cooldown, the read cache and the schema keep their contracts. A flow that is not prepared yet is still supported.
- The two commands do not write the same bytes: one changes the flow's row and the other updates it to the values it has. The difference was measured inside the tolerance of the D15 gate on one machine; it is not proven to be zero.

---

## Boundaries & Non-Goals

The library does not decide eligibility, does not learn the reason, and does not deliver anything. The Host keeps its own work, responses and timing neutral. This decision claims no equality of response times, adds no flow state, changes no schema, and authorizes no merge, qualification or release.
