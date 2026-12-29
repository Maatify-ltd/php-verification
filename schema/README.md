# Schema

Install assets for `maatify/php-verification`. [`001_verification_tables.sql`](001_verification_tables.sql) creates the three tables on **MariaDB 11.4** (the only engine verified; other engines and versions are not claimed until they have their own qualification). The package ships no migration runner: the host applies the file with its own install tooling, once, outside any consumer transaction (MySQL/MariaDB DDL commits implicitly). Every constraint below has a RED/GREEN integration test (`tests/Integration/SchemaConstraintsTest.php`).

The three tables are fixed by the approved design: `verification_codes`, `verification_scopes` and `verification_issuance_ledger`. The physical names carry the standard's `maa_verification_` prefix (`maa_verification_codes`, `maa_verification_scopes`, `maa_verification_issuance_ledger`); the logical names below are the unprefixed ones. There is no fourth table and no relation to any host table.

## Logical names

One name per concept, used by the design, the code and the DDL. A column listed here may only change through a documented contract change.

### `verification_scopes` — one row per `(actor_type, actor_id, purpose)`; the row that serializes a scope

| Column | Meaning |
|---|---|
| `id` | Scope identifier. |
| `actor_type`, `actor_id`, `purpose` | The scope key. Byte-exact binary collation; formats of `ActorType`, `ActorKey` and `VerificationPurpose`. |
| `latest_flow_id` | Pointer to the newest flow, which `latestFlow` reads. It is never a validity criterion. |
| `failure_total` | Monotonic count of charged attempts; never decreases. Failed attempts are charged; under an eligibility-neutral policy the attempt that an immediate consumption proved is charged too, so there the column counts attempts, not failures only. |
| `failure_base` | Non-decreasing reset base. A neutral immediate success leaves the base unchanged during a running window. The first charge after expiry sets it to the previous total, including when that charge is a neutral immediate success. The effective count is zero outside the window and otherwise equals `failure_total - failure_base`; it is not a column. |
| `failure_window_started_at` | Start of the fixed guess-budget window, set when an attempt is charged and no window is running. |
| `created_at` | UTC time the scope row was created. |

Every operation that starts, prepares, verifies, releases an issuance, invalidates or erases locks this row before the flows and codes of the scope. `inspect` and `latestFlow` lock nothing, `finalizeConsumption` and `releaseConsumption` lock only the flow's row, and the purge deletes ended flows without this lock (the [Package Reference](../VERIFICATION_PACKAGE_REFERENCE.md#the-core-engine) has the full rule).

### `verification_issuance_ledger` — one row per accepted flow

| Column | Meaning |
|---|---|
| `id` | The flow identifier (`FlowId`). A smaller id in a scope means an older flow. |
| `scope_id` | Owning scope. |
| `state` | A `FlowStateEnum` backing value, listed below. |
| `active_slot` | `1` while the flow is live, `NULL` otherwise. Inside the transaction that starts a flow after an earlier one, the row holds a higher number for one statement and then moves to `1`; no other transaction sees that number. |
| `created_at`, `expires_at`, `ended_at` | Start, expiry (start plus the policy TTL) and the time a terminal state was reached. |
| `flow_attempts`, `max_attempts` | Attempts used on this flow and the policy limit it was created with; 16-bit, so `VerificationPolicy` accepts `maxAttempts` from 1 to 65535. |
| `code_id` | Link to the stored code once one is issued; `NULL` before issuance for flows that never get a code, including one prepared without a code, and after the code was used under an eligibility-neutral policy. |
| `consume_token`, `consume_until`, `budget_mark` | Used only by `ConsumeModeEnum::TransactionalConsume`: the reservation proof, the end of the bounded reservation and the monotonic mark `failure_total` had when the flow was reserved. `NULL` for flows never reserved; a `consumed` flow keeps its `budget_mark` until the pending budget reset is applied, and is not purged before that. |

### `verification_codes` — the stored fingerprint, bound to one flow

| Column | Meaning |
|---|---|
| `id` | Code row identifier. |
| `flow_id` | The flow the row belongs to; at most one row per flow. The row of a flow prepared without a code is found only through this column. |
| `fingerprint` | HMAC fingerprint of the code. The raw code is never stored. For a flow prepared without a code: random bytes that belong to no issued code; the flow stays `open` and never accepts one. |
| `kind` | A `CodeKindEnum` backing value: `otp` or `token`. |
| `key_version` | The key version the fingerprint was derived with; 16-bit, so a current key version outside 1 to 65535 is refused as a configuration fault before the code row is written (the flow may already have been started). |
| `created_at`, `expires_at` | Issue time and expiry, which equals the flow's expiry. |

There is no attempts column on a code: attempts live on the flow and the shared guess budget lives on the scope.

## Flow states

`state` stores exactly the backing values of `Maatify\Verification\Enum\FlowStateEnum`:

| State | Live | Holds the slot | Terminal | Notes |
|---|---|---|---|---|
| `open` | yes | yes | no | Started, no code issued: not prepared yet, or prepared without a code (it then has a row in `verification_codes` and never becomes `active`). Also a flow of an eligibility-neutral policy whose code was used by an immediate consumption: `code_id` is `NULL` again, the row in `verification_codes` stays, and the flow never becomes `active` again. |
| `active` | yes | yes | no | A code was issued. |
| `consuming` | yes | yes | no | Reserved by `TransactionalConsume` only; counts toward the live-flow limit. |
| `consumed` | no | no | yes | Successful verification, except an immediate one under an eligibility-neutral policy (see `open`). A pending budget reset keeps it from being purged. |
| `expired` | no | no | yes | Expired with or without a code. |
| `exhausted` | no | no | yes | Reached its attempt limit. |
| `superseded` | no | no | yes | Replaced by a newer flow; never applied to `consuming`. |
| `invalidated` | no | no | yes | Invalidated by the consumer. |
| `released` | no | no | yes | Released after a confirmed delivery failure, or an issuance that failed before any secret left the library. |
| `consume_unconfirmed` | no | no | yes | A reservation ended, or its flow expired, with no known commit and no confirmed release. **Never restored**; it frees the slot. |

`consume_unconfirmed` is reached only from `consuming`. The database invariant is `(state IN ('open','active','consuming')) = (active_slot IS NOT NULL)` together with `UNIQUE(scope_id, active_slot)` and `active_slot` limited to `1` in this contract version, except for an `open` flow while it is being started.

## Database guarantees (verified on MariaDB 11.4)

| Guarantee | Enforced by |
|---|---|
| Identity is byte-exact: `ascii_bin`; `actor_type` and `purpose` match `[a-z][a-z0-9_]*`, `actor_id` matches `[A-Za-z0-9._:-]{1,64}`; widths 32, 64 and 64 | column types and `chk_maa_verification_scopes_actor_type`, `_actor_id`, `_purpose`; unique key `uq_maa_verification_scopes_key` |
| `failure_base` never exceeds `failure_total` | `chk_maa_verification_scopes_budget` |
| Only a known state is stored | `chk_maa_verification_ledger_state` |
| `active_slot` is `1` or `NULL`, or a higher number on an `open` flow; so a flow can be given a code or be reserved only in slot 1 | `chk_maa_verification_ledger_slot_value` |
| A live flow holds the slot and a terminal one never does | `chk_maa_verification_ledger_live_holds_slot` |
| At most one flow per scope in slot 1, so at most one with a usable code; terminal rows never conflict. That no other `open` flow is left beside it is kept by the library, under the scope lock | `uq_maa_verification_ledger_live_slot` over `(scope_id, active_slot)` |
| A terminal state carries an end time and a live one does not | `chk_maa_verification_ledger_ended` |
| Attempts never exceed a limit of at least one | `chk_maa_verification_ledger_attempts` |
| A flow expires after it starts | `chk_maa_verification_ledger_expiry` |
| `open` links no code and `active` links one | `chk_maa_verification_ledger_code_link` |
| Reservation columns come as a pair, and `consuming` carries a token and a budget mark | `chk_maa_verification_ledger_reservation` |
| A code is a 32-byte fingerprint of a known kind and key version, expiring after issue | `chk_maa_verification_codes_fingerprint`, `_kind`, `_key_version`, `_expiry` |
| One code per flow, and one flow per code | `uq_maa_verification_codes_flow`, `uq_maa_verification_ledger_code` |

Storage choices: the physical table prefix; no foreign keys (a foreign key adds parent-row locks that the concurrency tests do not cover); `DATETIME(6)` UTC columns written from the library's clock; `consume_token` as `VARCHAR(64)`; the fingerprint as a raw 32-byte `VARBINARY(32)` (HMAC-SHA256); and the `ended_at`, `code_link` and `reservation` invariants above.

The state transitions themselves are statements of the repositories (`src/Repository/Pdo/`, internal): each is a conditional `UPDATE` naming the state it leaves, and the constraints above make a half-done transition impossible.
