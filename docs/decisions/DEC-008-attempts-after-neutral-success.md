# DEC-008 — Attempts Go On After a Neutral Success

- **Decision ID:** `DEC-008`
- **Title:** Attempts Go On After a Neutral Success
- **Status:** `ACTIVE`
- **Date:** `2026-12-22`
- **Decision Authority / Deciders:** Owner (contract and authorization); the mechanism is the executor's, submitted for Lead acceptance with the change
- **Scope / Concern:** Public contract / eligibility neutrality
- **Canonical Contract / Current Owner:** [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) (the core engine); [`docs/design.md`](../design.md) §3.2, §3.7 and §3.11
- **Supersedes:** None. It completes D15 and leaves D14, D19 and the budget rules as they are.
- **Superseded By:** None

---

## Context

Under an eligibility-neutral policy an immediate consumption ended the flow before counting the attempt. From then on failures were charged to the scope's budget only, so another session saw the attempts stand still and the flow disappear, where a flow without a code counted down to its limit. The difference told that session that a code had been used, and therefore that one existed. [Issue #48](https://github.com/Maatify-ltd/php-verification/issues/48) records the witness.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> أتح للمستهلك الحفاظ على نفس عداد المحاولات ونتيجة الاستنفاد في الحالتين حتى انتهاء المهلة أو الاستبدال. تُحسب المحاولة الصحيحة ضمن الحد مرة واحدة، ويظل النجاح في المحاولة الخامسة ممكنًا مرة واحدة. لا تُصنّف النجاح فشلًا في ميزانية النطاق.

> يظل السر مستهلكًا نهائيًا. لا إعادة قبول أو حجز أو تجهيز أو إرسال، ولا نقل محاولة إلى دورة بديلة. افصل قابلية احتساب المحاولة عن صلاحية السر.

> احصر الحل في السياسة المعنية مع بقاء بقية السياسات والحجز على سلوكها.

### English Translation

> Let the consumer keep the same attempt counter and the same exhaustion result in both cases until expiry or replacement. The correct attempt counts once within the limit, and success on the fifth attempt stays possible once. Do not classify the success as a failure in the scope's budget.

> The secret stays consumed for good: no renewed acceptance, reservation, preparation or delivery, and no attempt moved to a replacement flow. Separate whether an attempt can be counted from whether the secret is valid.

> Confine the solution to the policy concerned; the other policies and the reservation keep their behaviour.

### Owner Confirmation

The contract is the text of issue #48; the Owner authorized its implementation on 2026-12-22 (comment 7968035235).

### Mechanism

On a correct code under `eligibilityNeutral` with `ImmediateConsume`, one update moves the flow from `active` to `open`, clears `code_id` and counts the attempt; at the limit the flow then ends `exhausted`. That is the stored state of a flow prepared without a code (`DEC-007`), so every later operation treats the two alike without a rule of its own.

---

## Rationale

`DEC-007` already rests the refusal on the state: only the stored code of an `active` flow is accepted, and the row bound to the flow refuses a second preparation. Reusing that state separates the counting from the secret with no new state, column or read rule. Keeping the flow `consumed` and teaching each operation to go on counting it was rejected: `verify`, both reads, the start, the preparation, the invalidation and the purge would each need the exception, and one forgotten would be a new difference.

---

## Consequences

- The meaning of `live`, `inspect` and `latestFlow` (`DEC-006`) does not change: a live flow is one that still counts attempts, as it already was for a flow without a code. What changes is that a neutral success no longer ends the flow, so these reads still show it. The proof of a success is the result of `verify`.
- After a neutral success `OnlyIfNoActive` finds a live flow, `invalidateAllFor` counts it, and `verify` needs the key version stored with it.
- The ledger no longer records `consumed` for these flows; a consumer that needs the record keeps it from the result of `verify`.
- The schema does not change. Rows already `consumed` stay as they are.

---

## Boundaries & Non-Goals

`TransactionalConsume` is unchanged, so a finalized reservation is still visible under a neutral policy.

**Open, not decided here: the budget.** A success resets the scope's budget (D19, design §3.7) and a wrong attempt adds to it. When that wrong attempt is the last one the budget allows, one scope goes on and the other is refused until the window ends. The requirements cannot all hold there: with the approved rule the difference stays, letting the refused scope go on gives extra guesses, and making the two equal means charging the success to the budget. This decision keeps the approved rule and records the difference in a test; changing it needs the Owner.

It claims no equality of response times and authorizes no merge, qualification or release.
