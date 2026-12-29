-- maatify/php-verification — schema 001: the three tables of the verification library.
--
-- Target: MariaDB 11.4 (the only engine verified; CHECK behavior on other
-- engines and versions is not claimed).
-- Engine: InnoDB. Apply once, outside any consumer transaction: MySQL/MariaDB DDL commits
-- implicitly. The package ships no migration runner; the host applies this file with its
-- own install tooling.
--
-- Policies
--   * Names: tables use the `maa_verification_` prefix (Package Building Standard, Schema
--     Rules). The logical names in schema/README.md (`verification_scopes` etc.) are the
--     table names without that prefix.
--   * Time: every DATETIME(6) is UTC and is written by the library from its injected clock.
--     No column has a database default for time and no statement of the library uses NOW().
--   * Identity: `actor_type`, `actor_id` and `purpose` use the byte-exact ascii_bin
--     collation, so the unique key treats "A" and "a", and "5" and "005", as different
--     values, exactly as the library's value objects do. Their formats are also enforced
--     here as defense in depth. Strict SQL mode is assumed (MariaDB default): without it a
--     value outside the character set could be altered instead of rejected.
--   * No foreign keys. Rows reference each other by id only, and the library keeps those
--     references consistent under the scope row lock. A foreign key adds parent-row
--     locks that the concurrency tests do not cover, and the consume-confirmation path must not wait on the scope row.
--     No row relates to a host table: `actor_id` is "Host-provided ID. No FK."
--   * Uniqueness: one scope per (`actor_type`, `actor_id`, `purpose`); at most one live flow per scope, through
--     `scope_id` with `active_slot`, where ended flows hold NULL and never conflict; at most one code row per
--     flow (`flow_id`); and a code row linked by at most one flow (`code_id`, where NULL never conflicts).
--   * Order: there is no display order. A smaller flow id in a scope is an older flow.
--   * Deletion: rows are never deleted by the lifecycle, only by two operations. The periodic purge
--     (`PurgeExpiredCodes`) removes ended flows and their codes after the retention it is given, then the
--     scopes left without flows. An erasure (`eraseActor`) removes every row of one actor.
--   * `failure_total`: under an eligibility-neutral policy the attempt that an immediate consumption proved is
--     charged here too, so it counts attempts there and not failures only (see schema/README.md).
--   * `active_slot`: 1 while a flow is live, NULL otherwise (this contract version allows
--     one live flow per scope). Live states are open, active and consuming. Within the
--     transaction that starts it, a flow that follows another holds a higher number first and
--     then moves to 1, so that its entry in the live-slot index is followed by one of its own
--     scope; without that, the server also locks an entry of another scope. A flow outside
--     slot 1 can only be open, so it can never be given a code or be reserved there.

CREATE TABLE `maa_verification_scopes` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Scope id; the lock row of every operation on the scope.',
    `actor_type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Actor type, [a-z][a-z0-9_]*, at most 32 bytes. Byte-exact.',
    `actor_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Host-provided ID. No FK. [A-Za-z0-9._:-], 1 to 64 bytes. Byte-exact.',
    `purpose` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Purpose, [a-z][a-z0-9_]*, at most 64 bytes. Byte-exact.',
    `latest_flow_id` BIGINT UNSIGNED NULL COMMENT 'Newest flow id, read by latestFlow; never a validity criterion.',
    `failure_total` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Monotonic count of charged attempts (see header); never decreases.',
    `failure_base` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Reset base; only rises. Effective count = failure_total - failure_base.',
    `failure_window_started_at` DATETIME(6) NULL COMMENT 'Start of the fixed guess-budget window; set when an attempt is charged and none is running.',
    `created_at` DATETIME(6) NOT NULL COMMENT 'UTC time the scope row was created.',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_maa_verification_scopes_key` (`actor_type`, `actor_id`, `purpose`),
    CONSTRAINT `chk_maa_verification_scopes_actor_type` CHECK (
        `actor_type` REGEXP '^[a-z]' AND `actor_type` NOT REGEXP '[^a-z0-9_]'
    ),
    CONSTRAINT `chk_maa_verification_scopes_actor_id` CHECK (
        CHAR_LENGTH(`actor_id`) >= 1 AND `actor_id` NOT REGEXP '[^A-Za-z0-9._:-]'
    ),
    CONSTRAINT `chk_maa_verification_scopes_purpose` CHECK (
        `purpose` REGEXP '^[a-z]' AND `purpose` NOT REGEXP '[^a-z0-9_]'
    ),
    CONSTRAINT `chk_maa_verification_scopes_budget` CHECK (`failure_base` <= `failure_total`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin
  COMMENT='Verification scopes: one row per (actor_type, actor_id, purpose); lock point and guess budget.';

CREATE TABLE `maa_verification_issuance_ledger` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Flow id (FlowId). A smaller id in a scope is an older flow.',
    `scope_id` BIGINT UNSIGNED NOT NULL COMMENT 'Owning scope id. Consistency kept by the library under the scope lock; no FK.',
    `state` VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'FlowStateEnum backing value.',
    `active_slot` BIGINT UNSIGNED NULL COMMENT '1 while the flow is live, NULL otherwise. A higher number only while the flow is being started.',
    `created_at` DATETIME(6) NOT NULL COMMENT 'UTC time the flow was accepted.',
    `expires_at` DATETIME(6) NOT NULL COMMENT 'UTC expiry: created_at plus the policy TTL.',
    `ended_at` DATETIME(6) NULL COMMENT 'UTC time a terminal state was reached; NULL while live.',
    `flow_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Attempts used on this flow.',
    `max_attempts` SMALLINT UNSIGNED NOT NULL COMMENT 'Attempt limit this flow was created with.',
    `code_id` BIGINT UNSIGNED NULL COMMENT 'Stored code row once issued; NULL before that and after a neutral immediate use. No FK (see header).',
    `consume_token` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'TransactionalConsume only: reservation proof.',
    `consume_until` DATETIME(6) NULL COMMENT 'TransactionalConsume only: end of the bounded reservation.',
    `budget_mark` BIGINT UNSIGNED NULL COMMENT 'TransactionalConsume only: failure_total when the flow was reserved.',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_maa_verification_ledger_live_slot` (`scope_id`, `active_slot`),
    KEY `ix_maa_verification_ledger_scope_created` (`scope_id`, `created_at`),
    KEY `ix_maa_verification_ledger_state_expiry` (`state`, `expires_at`),
    UNIQUE KEY `uq_maa_verification_ledger_code` (`code_id`),
    CONSTRAINT `chk_maa_verification_ledger_state` CHECK (
        `state` IN ('open', 'active', 'consuming', 'consumed', 'expired', 'exhausted',
                    'superseded', 'invalidated', 'released', 'consume_unconfirmed')
    ),
    CONSTRAINT `chk_maa_verification_ledger_slot_value` CHECK (
        `active_slot` IS NULL OR `active_slot` = 1 OR (`active_slot` > 1 AND `state` = 'open')
    ),
    CONSTRAINT `chk_maa_verification_ledger_live_holds_slot` CHECK (
        (`state` IN ('open', 'active', 'consuming')) = (`active_slot` IS NOT NULL)
    ),
    CONSTRAINT `chk_maa_verification_ledger_ended` CHECK (
        (`state` IN ('open', 'active', 'consuming')) = (`ended_at` IS NULL)
    ),
    CONSTRAINT `chk_maa_verification_ledger_attempts` CHECK (
        `max_attempts` >= 1 AND `flow_attempts` <= `max_attempts`
    ),
    CONSTRAINT `chk_maa_verification_ledger_expiry` CHECK (`expires_at` > `created_at`),
    CONSTRAINT `chk_maa_verification_ledger_code_link` CHECK (
        (`state` <> 'open' OR `code_id` IS NULL) AND (`state` <> 'active' OR `code_id` IS NOT NULL)
    ),
    CONSTRAINT `chk_maa_verification_ledger_reservation` CHECK (
        ((`consume_token` IS NULL) = (`consume_until` IS NULL))
        AND (`state` <> 'consuming' OR (`consume_token` IS NOT NULL AND `budget_mark` IS NOT NULL))
    )
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin
  COMMENT='Issuance ledger: one row per accepted flow; lifecycle state, live slot and reservation columns.';

CREATE TABLE `maa_verification_codes` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Code row id.',
    `flow_id` BIGINT UNSIGNED NOT NULL COMMENT 'Flow the row belongs to; at most one row per flow. No FK (see header).',
    `fingerprint` VARBINARY(32) NOT NULL COMMENT 'Raw 32-byte HMAC-SHA256 fingerprint, or random bytes for a flow prepared without a code. The raw code is never stored.',
    `kind` VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'CodeKindEnum backing value: otp or token.',
    `key_version` SMALLINT UNSIGNED NOT NULL COMMENT 'Key version the fingerprint was derived with; at least 1.',
    `created_at` DATETIME(6) NOT NULL COMMENT 'UTC issue time.',
    `expires_at` DATETIME(6) NOT NULL COMMENT 'UTC expiry; equals the flow expiry.',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_maa_verification_codes_flow` (`flow_id`),
    CONSTRAINT `chk_maa_verification_codes_fingerprint` CHECK (LENGTH(`fingerprint`) = 32),
    CONSTRAINT `chk_maa_verification_codes_kind` CHECK (`kind` IN ('otp', 'token')),
    CONSTRAINT `chk_maa_verification_codes_key_version` CHECK (`key_version` >= 1),
    CONSTRAINT `chk_maa_verification_codes_expiry` CHECK (`expires_at` > `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin
  COMMENT='Stored code fingerprints, one per flow. No attempts column: attempts live on the flow and scope.';
