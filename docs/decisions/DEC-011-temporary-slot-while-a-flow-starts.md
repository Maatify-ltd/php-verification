# DEC-011 — A Flow May Hold Another Slot Number While It Is Being Started

- **Decision ID:** `DEC-011`
- **Title:** A Flow May Hold Another Slot Number While It Is Being Started
- **Status:** `ACTIVE`
- **Date:** `2026-12-29`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Persistence contract / live-slot constraint
- **Canonical Contract / Current Owner:** [`schema/`](../../schema/README.md)
- **Supersedes:** None. It amends the `CHECK` clause of D4 only.
- **Superseded By:** None

---

## Context

D4 allows one live flow per scope and lets `active_slot` hold only `1` or `NULL`. The unique key on `(scope_id, active_slot)` refuses a second live flow.

When a flow is replaced, its entry for slot 1 stays in that key, marked as deleted, until the server purges it. MariaDB checks a new entry for the same slot by locking the old one and the entry that follows it, which belongs to another scope or is the end of the index. In a transaction of the consumer that lock stays until the commit. Meanwhile requests of the neighbouring scopes could wait, the first flow of every new scope could wait, the purge or an erasure could wait, and two purposes started in one transaction could deadlock with a request for the second.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> صلّح الرابعة كمان: PR تالت يغيّر قيد الجدول، و[المستهلك] هيحتاج ALTER قبل الترقية، من غير دمج

"The fourth" is the finding described under Context. The brackets replace the name of a consumer.

### English Translation

> Fix the fourth one too: a third pull request that changes the table's constraint, and [the consumer] will need an ALTER before upgrading, without merging.

### What Changes

- A flow that follows another in its scope is stored with a number above 1 (the id of the flow before it, plus one) and moved to slot 1 by the next statement of the same transaction. The entry that follows slot 1 is then the new flow's own.
- `chk_maa_verification_ledger_slot_value` accepts `NULL`, `1`, or a number above 1 for an `open` flow only.
- `active_slot` becomes `BIGINT UNSIGNED`, because the number is taken from a flow id.

### Owner Confirmation

The Owner asked for the change to the constraint on 2026-12-29. The form above was chosen by the Lead and takes effect only if the Owner accepts it by merging the pull request that carries this record.

---

## Rationale

- An index on `active_slot DESC`, or a key on a generated column, moves the lock to the scope before instead of removing it.
- A number that repeats within a scope could meet its own deleted entry and lock the neighbour again. A flow id grows with every flow, so the number never repeats.
- Keeping `TINYINT` would need a number that wraps around, with a small chance of that repetition. Changing the `CHECK` alone already makes MariaDB rebuild the table, so the wider column adds no further step.

---

## Consequences

- After a commit, a live flow holds `1` as before, and nothing a consumer reads changes.
- The database alone now guarantees at most one flow in slot 1, and that only a flow in slot 1 can be given a code or be reserved. It no longer refuses, by itself, a second `open` flow under another number. Such a flow could never be given a code, and the library writes one only inside the transaction that moves it to slot 1.
- **A table that already exists must be changed before the code is upgraded.** The code before this change works with the changed table. The code after it, on an unchanged table, still starts the first flow of a scope and fails every later one. The statement is in [`CHANGELOG.md` as of `fc522d7`](https://github.com/Maatify-ltd/php-verification/blob/fc522d786e533a0b9f90e9806f72f277bce960d3/CHANGELOG.md#changed).
- A start that follows another flow sends one more statement.
- If more than one live flow per scope is ever enabled (D14), the numbers used while starting must stay above the highest slot.

---

## Boundaries & Non-Goals

`maxLiveFlows` stays 1, and the other constraints, the public signatures and the rest of D1–D22 are unchanged. This record authorizes no merge, qualification or release, and no change in any consumer.
