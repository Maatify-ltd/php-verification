# DEC-012 — The Management Search Is Outside Eligibility Neutrality

- **Decision ID:** `DEC-012`
- **Title:** The Management Search Is Outside Eligibility Neutrality
- **Status:** `ACTIVE`
- **Date:** `2026-12-29`
- **Decision Authority / Deciders:** Owner (the search, and the choice between the two options); Lead (wording of the boundary, in review of the change)
- **Scope / Concern:** Public contract / eligibility neutrality / operational reads
- **Canonical Contract / Current Owner:** [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) (Management search); [`docs/design.md`](../design.md) §3.2 and §3.11
- **Supersedes:** None. It bounds D15, and rule 2 of design §3.11 ("everything the library returns"), for the management search only.
- **Superseded By:** None

---

## Context

The Package Building Standard (§15) asks for operational reads across actors, and the management search answers it: it reports what every flow is. Among the statuses, `Reserved`, `Consumed` and `ConsumeUnconfirmed` are reached only by a flow whose right code was presented. Under an eligibility-neutral policy verified with `TransactionalConsume` they therefore show that a code existed, and so, where the Host issues codes only to accounts, that an account exists. A review of pull request #71 by an agent separate from its author showed that the documents of that change still said no read tells whether a code was issued.

---

## Decision

The management search is a surface for the operator and is outside eligibility neutrality.

1. It reports every flow status and the guess budget as they are.
2. `open` and `active` stay the one status `Pending`, so a waiting flow does not tell whether it has a code.
3. It can show that a code existed once the right code was presented under `TransactionalConsume`: the statuses above, and the budget reset that follows a confirmed consumption. A right code consumed immediately under a neutral policy stays indistinguishable from any other attempt (`DEC-008`).
4. The Host authorizes who may call it, and never shows it, or anything derived from it, to the actor being verified or to an anonymous caller.

Every other operation and read keeps the neutrality of D15.

### Owner-Approved Source Text (Arabic Original)

On the search:

> لا انا شايف اننا نضيفها دلوقت بنظام الـ pagination علشان الفلاتر توفر للمدير البحث في نظام متبع في البرسستنس بنشتغل بيه وبنمشي بيه في الشغل بحيث يوفر كل البحث الممكن

On neutrality, the option chosen:

> صلّح الكل: أسيب كل الحالات بقرار مسجل، وأصلّح الباقي وأضيف الناقص، من غير دمج

### English Translation

> No, I think we add it now, with the pagination system that the persistence package follows and that we work with, so that the filters give the manager every search that is possible.

> Fix everything: keep every status with a recorded decision, fix the rest and add what is missing, without merging.

### Owner Confirmation

Chosen by the Owner on 2026-12-29 in the working session, after the review. The options put to the Owner were to keep every status and state that the search is outside neutrality, or to fold the revealing statuses into `Pending`. The second quotation is the text of the chosen option, which the Lead worded.

---

## Rationale

Neutrality keeps a requester from learning whether an account exists. The operator of the Host is not that requester: the Host itself decides which subject gets a code. Folding the statuses for every purpose would have removed the search for successful and unconfirmed verifications altogether, to hide from the operator what the operator's own application knows. Folding them for neutral purposes only was not among the options put to the Owner; it would hide less than it seems, because a confirmed consumption already shows under a neutral policy (`DEC-008`).

---

## Consequences

- The documents of the search say that it is outside neutrality, and what it can show.
- A Host whose operators must not learn which subjects have accounts does not give them this search.
- No option, schema change or change of any existing operation or read.

---

## Boundaries & Non-Goals

`verify`, `inspect`, `latestFlow` and every other operation of the service are unchanged. The decision claims nothing about response times and authorizes no merge, qualification or release.
