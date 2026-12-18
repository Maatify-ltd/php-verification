# Schema

Install assets for `maatify/php-verification`. This stage fixes the **logical names and the state representation** the three approved tables will use. The DDL itself (column types, collation, indexes, `CHECK` constraints) and its tests against a real MariaDB 11.4 arrive in the persistence stage (P2); until then no SQL file ships here and nothing below is an installable schema.

The three tables are fixed by the approved design: `verification_codes`, `verification_scopes` and `verification_issuance_ledger`. There is no fourth table and no foreign key or join to any host table.

## Logical names (reconciled in the public-contract stage)

One name per concept, used by the design, the code and the future DDL. A column listed here may only change through a documented contract change.

### `verification_scopes` — one row per `(actor_type, actor_id, purpose)`; the lock point of every operation

| Column | Meaning |
|---|---|
| `id` | Scope identifier. |
| `actor_type`, `actor_id`, `purpose` | The scope key. Byte-exact binary collation; formats of `ActorType`, `ActorKey` and `VerificationPurpose`. |
| `latest_flow_id` | Pointer to the newest flow, for ordering and diagnosis only. It is never a validity criterion. |
| `failure_total` | Monotonic count of charged failures; never decreases. |
| `failure_base` | Reset base; only ever rises. The effective failure count is `failure_total - failure_base` and is not a column. |
| `failure_window_started_at` | Start of the fixed guess-budget window, set when a failure is recorded. |

### `verification_issuance_ledger` — one row per accepted flow

| Column | Meaning |
|---|---|
| `id` | The flow identifier (`FlowId`). A smaller id in a scope means an older flow. |
| `scope_id` | Owning scope. |
| `state` | A `FlowState` backing value, listed below. |
| `active_slot` | `1` while the flow is live, `NULL` otherwise. |
| `created_at`, `expires_at`, `ended_at` | Start, expiry (start plus the policy TTL) and the time a terminal state was reached. |
| `flow_attempts`, `max_attempts` | Attempts used on this flow and the policy limit it was created with. |
| `code_id` | Link to the stored code once one is issued; `NULL` before issuance and for flows that never get a code. |
| `consume_token`, `consume_until`, `budget_mark` | Used only by `ConsumeMode::TransactionalConsume`: the reservation proof, the end of the bounded reservation and the monotonic mark `failure_total` had when the flow was reserved. `NULL` for flows never reserved; a `consumed` flow keeps its `budget_mark` until the pending budget reset is applied, and is not purged before that. |

### `verification_codes` — the stored fingerprint, bound to one flow

| Column | Meaning |
|---|---|
| `id` | Code row identifier. |
| `flow_id` | The flow the code belongs to; at most one code per flow. |
| `fingerprint` | HMAC fingerprint of the code. The raw code is never stored. |
| `kind` | A `CodeKind` backing value: `otp` or `token`. |
| `key_version` | The key version the fingerprint was derived with. |
| `created_at`, `expires_at` | Issue time and expiry, which equals the flow's expiry. |

There is no attempts column on a code: attempts live on the flow and the shared guess budget lives on the scope.

## Flow states

`state` stores exactly the backing values of `Maatify\Verification\Enum\FlowState`:

| State | Live | Holds the slot | Terminal | Notes |
|---|---|---|---|---|
| `open` | yes | yes | no | Started, no code yet. |
| `active` | yes | yes | no | A code was issued. |
| `consuming` | yes | yes | no | Reserved by `TransactionalConsume` only; counts toward the live-flow limit. |
| `consumed` | no | no | yes | Successful verification. A pending budget reset keeps it from being purged. |
| `expired` | no | no | yes | Expired with or without a code. |
| `exhausted` | no | no | yes | Reached its attempt limit. |
| `superseded` | no | no | yes | Replaced by a newer flow; never applied to `consuming`. |
| `invalidated` | no | no | yes | Invalidated by the consumer. |
| `released` | no | no | yes | Released after a confirmed delivery failure, or an issuance that failed before any secret left the library. |
| `consume_unconfirmed` | no | no | yes | A reservation ended, or its flow expired, with no known commit and no confirmed release. **Never restored**; it frees the slot. |

`consume_unconfirmed` is reached only from `consuming`. The database invariant the DDL must enforce is `(state IN ('open','active','consuming')) = (active_slot IS NOT NULL)` together with `UNIQUE(scope_id, active_slot)` and `active_slot` limited to `1` in this contract version.

This directory ships with the distributed artifact so the install path is stable from the first release.
