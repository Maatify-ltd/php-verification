# DEC-008 — Attempts Go On After a Neutral Success

- **Decision ID:** `DEC-008`
- **Title:** Attempts Go On After a Neutral Success
- **Status:** `ACTIVE`
- **Date:** `2026-12-22`
- **Decision Authority / Deciders:** Owner (contract, budget rule and authorization); Lead (acceptance of the mechanism, in review of the change)
- **Scope / Concern:** Public contract / eligibility neutrality / guess budget
- **Canonical Contract / Current Owner:** [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) (the core engine); [`docs/design.md`](../design.md) §3.2, §3.7 and §3.11
- **Supersedes:** None. It completes D15 and amends one rule of design §3.7, the budget reset on success, for an immediate consumption under an eligibility-neutral policy only. D14 and D19 stay as they are.
- **Superseded By:** None

---

## Context

Under an eligibility-neutral policy an immediate consumption ended the flow before counting the attempt. From then on failures were charged to the scope's budget only, so another session saw the attempts stand still and the flow disappear, where a flow without a code counted down to its limit. The difference told that session that a code had been used, and therefore that one existed. The same success also reset the scope's budget, so where the wrong attempt used the budget up, one session was refused and the other was not. [Issue #48](https://github.com/Maatify-ltd/php-verification/issues/48) records the witness and the discussion.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> أتح للمستهلك الحفاظ على نفس عداد المحاولات ونتيجة الاستنفاد في الحالتين حتى انتهاء المهلة أو الاستبدال. تُحسب المحاولة الصحيحة ضمن الحد مرة واحدة، ويظل النجاح في المحاولة الخامسة ممكنًا مرة واحدة. ...

> يظل السر مستهلكًا نهائيًا. لا إعادة قبول أو حجز أو تجهيز أو إرسال، ولا نقل محاولة إلى دورة بديلة. افصل قابلية احتساب المحاولة عن صلاحية السر.

> احصر الحل في السياسة المعنية مع بقاء بقية السياسات والحجز على سلوكها.

On the budget, after the conflict was raised:

> حصريًا عند اجتماع `eligibilityNeutral=true` و`ImmediateConsume`، تصبح ميزانية النطاق ميزانية محاولات. يستهلك النجاح وحدة واحدة مثل المحاولة الخاطئة، دون تصفير الرصيد أو إعادة بدء النافذة القائمة. إذا كان أول محاولة محتسبة يبدأ النافذة. يظل الإثبات ناجحًا حتى عند آخر وحدة متاحة، ويُمنع التحقق التالي حتى انتهاء النافذة ولو استُبدلت الدورة. يُحسب النجاح مرة واحدة على الدورة ومرة واحدة على ميزانية النطاق، ولا يُسجل كنتيجة تحقق فاشلة.

> لا تغيير في السياسات غير المحايدة أو مسار الحجز `TransactionalConsume` بما فيه الإنهاء والتراجع.

### English Translation

> Let the consumer keep the same attempt counter and the same exhaustion result in both cases until expiry or replacement. The correct attempt counts once within the limit, and success on the fifth attempt stays possible once. ...

> The secret stays consumed for good: no renewed acceptance, reservation, preparation or delivery, and no attempt moved to a replacement flow. Separate whether an attempt can be counted from whether the secret is valid.

> Confine the solution to the policy concerned; the other policies and the reservation keep their behaviour.

> Only where `eligibilityNeutral=true` and `ImmediateConsume` meet, the scope's budget becomes a budget of attempts. The success takes one unit like a wrong attempt, without resetting the balance or restarting the running window. If it is the first counted attempt it starts the window. The proof still succeeds on the last available unit, and the next verification is refused until the window ends, even if the flow was replaced. The success is counted once on the flow and once on the scope's budget, and is not recorded as a failed verification result.

> No change to the policies that are not neutral, or to the reservation path `TransactionalConsume`, its finalization and rollback included.

### Owner Confirmation

The contract is the text of issue #48; the Owner authorized its implementation on 2026-12-22 (comment 7968035235). The issue first said that a success is not classed as a failure in the scope's budget. The conflict between that sentence and neutrality was raised with two options (comment 7969064655), and the Owner chose the second on 2026-12-22 (comment 7969180424), which is the source of the budget text above and replaces the earlier constraint in this scope alone.

### Mechanism

On a correct code under `eligibilityNeutral` with `ImmediateConsume`, one update moves the flow from `active` to `open`, clears `code_id` and counts the attempt; at the limit the flow then ends `exhausted`. That is the stored state of a flow prepared without a code (`DEC-007`), so every later operation treats the two alike without a rule of its own. The scope's budget is charged by the same code that charges a wrong attempt.

---

## Rationale

`DEC-007` already rests the refusal on the state: only the stored code of an `active` flow is accepted, and the row bound to the flow refuses a second preparation. Reusing that state separates the counting from the secret with no new state, column or read rule. Keeping the flow `consumed` and teaching each operation to go on counting it was rejected: `verify`, both reads, the start, the preparation, the invalidation and the purge would each need the exception, and one forgotten would be a new difference.

For the budget, three wishes could not hold together at its edge: no visible difference, no extra guess for the refused side, and no charge for the success. Keeping the reset left the difference; letting the refused side go on would have weakened the protection. Charging the success closes the difference and only makes the protection stricter.

---

## Consequences

- The meaning of `live`, `inspect` and `latestFlow` (`DEC-006`) does not change: a live flow is one that still counts attempts, as it already was for a flow without a code. What changes is that a neutral success no longer ends the flow, so these reads still show it. The proof of a success is the result of `verify`.
- After a neutral success `OnlyIfNoActive` finds a live flow, `invalidateAllFor` counts it, and `verify` needs the key version stored with it.
- The ledger no longer records `consumed` for these flows; a consumer that needs the record keeps it from the result of `verify`.
- The budget of a neutral policy with `ImmediateConsume` counts attempts, and `failure_total` with it. A caller who succeeded after many wrong attempts keeps the count until the window ends and may be refused meanwhile. The limits and windows stay the consumer's to configure; no option was added and no default changed.
- The schema does not change. Rows already `consumed` stay as they are.

---

## Boundaries & Non-Goals

`TransactionalConsume` is unchanged, so a finalized reservation is still visible under a neutral policy: it ends the flow and resets the budget. Every other policy still ends the flow and resets the budget on success.

It claims no equality of response times and authorizes no merge, qualification or release.
