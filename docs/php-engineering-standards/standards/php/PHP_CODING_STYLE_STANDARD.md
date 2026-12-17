# PHP Coding Style Standard

## Standard Metadata

- **Standard ID:** `std-php-coding-style`
- **Standard Version:** `1.1.0`
- **Standard Version Format:** `MAJOR.MINOR.PATCH`

## 1. Purpose and Canonical Ownership

This Standard is the sole canonical owner of the following contract:

```text
Repository-Owned PHP Source Coding Style / Formatting Contract
```

It does not own or redefine:

- architecture;
- source placement;
- module or package structure;
- namespace architecture beyond requirements imposed directly by the selected coding-style reference;
- DocBlock coverage or DocBlock requirements;
- documentation language;
- API or BFF contracts;
- runtime behavior;
- testing architecture; or
- CI orchestration.

Other Standards remain the canonical owners of those concerns. This Standard does not collect their rules as local coding-style preferences.

## 2. Reference and Baseline

The PHP-FIG PER/PSR coding-style family is the reference for PHP formatting decisions in Maatify-owned PHP code. This Standard does not claim exhaustive mechanical conformance to a single external PER version, and it does not require proving coverage for every rule in that reference.

When a suitable formatter is available for the scope, the formatting baseline is a **supported, ready-made formatter** configured with a simple, version-controlled, non-risky preset/ruleset that is actually supported by the formatter and PHP syntax used by the scope. `@PER-CS3x0` is an acceptable practical starting point when it is supported by the selected tool/runtime; it is not a claim of full PER-CS 3.1 conformance. A repository MAY use another supported preset or an explicitly documented narrow adjustment when needed, but it MUST NOT introduce a floating alias that changes formatting without review.

If no suitable formatter is available for the project and its PHP syntax, the repository MUST still keep formatting consistent and readable through direct formatting review. No dummy config, exemption record, or extra decision is required for that fallback.

## 3. Applicability

This Standard applies to repository-owned, manually maintained PHP code within the scope that passes the canonical applicability evaluation owned by this Standard.

When present, the applicable scope includes:

- runtime PHP source;
- tests;
- PHP CLI scripts;
- examples;
- bootstrap and configuration PHP files;
- PHP-based tooling and configuration files; and
- maintained PHP portions within mixed PHP files.

This Standard does not apply to:

- `vendor/`;
- third-party source not owned by the repository; or
- generated PHP code that is not manually maintained.

The presence of this Standard in a Profile produces only a Candidate Standard Reference during structural/transitive resolution. Final applicability is determined at Stage 2 by this Standard against the actual activation scope and artifact facts; Profile composition does not override that evaluation.

## 4. Normative Contract

1. Applicable PHP source MUST be formatted consistently and kept readable. Formatting rules MUST be stable, explicit, and version-controlled in repository-owned configuration.
2. The selected formatter configuration MUST be non-risky: it MUST NOT change runtime behavior, semantics, public meaning, or remove explanatory comments/DocBlocks. Documentation coverage and meaning remain owned by the applicable documentation Standards.
3. The configured preset/ruleset MUST be the one actually supported by the selected formatter and by the PHP syntax used in the scope. Repositories MUST NOT force an unsupported formatter/runtime combination, and MUST NOT block valid project PHP syntax because a style tool cannot parse it.
4. Additional local formatting rules are allowed only for a concrete, documented need. They MUST remain narrow, transparent, and non-conflicting with the selected supported preset. This Standard MUST NOT be used to collect architecture, typing, autoload, security, testing, or documentation rules owned by other Standards.
5. When Composer is used and a formatter is configured, repositories SHOULD expose `composer format` and `composer format:check` (or equivalent documented commands) that use the same configuration. A repository MAY choose a different supported formatter when it better fits the scope; it does not need to migrate solely for tool preference.
6. Adoption of this Standard does not require automatic mass reformatting of existing consumers. Existing formatting drift is handled by normal scoped work, not by a standalone formatting project.

## 5. Verification

When a supported formatter is available for the scope, the repository MUST provide a deterministic, repository-owned, non-mutating formatting check.

The check:

- MUST use the repository's version-controlled formatter configuration;
- MUST run on one PHP environment that supports the formatter and can parse the project's PHP syntax;
- SHOULD run as a focused style check, not as a matrix multiplied across every runtime/DB lane;
- MUST NOT rewrite files during a required quality gate; and
- MUST be runnable locally with the same verification contract used by CI.

This Standard does not require a custom supplemental checker, conformance suite, mutation evidence, or per-rule proof to compensate for formatter coverage gaps. When a specific formatting rule is unsupported, misleading, or conflicts with valid syntax, the repository MUST handle that rule narrowly and transparently (adjust, replace, or exclude the rule, or use a supported formatter) without weakening unrelated safety, static-analysis, syntax, test, or documentation requirements.

If no suitable formatter is available for the project's PHP syntax, use direct formatting review as the temporary/manual fallback and do not run an unsupported tool as proof. This fallback does not by itself make a product release-invalid; real implementation, syntax, test, security, and documentation failures remain blocking under their owning contracts.

When independently applicable, `CI_WORKFLOW_STANDARD.md` remains the sole canonical owner of CI execution and enforcement. Referencing it by canonical filename does not create a Required Standard, Candidate dependency, or pinned-file requirement, and does not expand Project Host composition. This Standard does not define CI orchestration or duplicate CI workflow rules.

## 6. Versioning and Change Control

The Standard ID and Standard Version are governed by the central `STANDARD_VERSIONING_POLICY_AR.md`. This central governance policy is referenced by canonical filename only; it is not a dependency of this Standard's consumer Adoption Set, does not create a Required Standard or pinned-file requirement, and need not be copied into a consumer solely because this Standard is adopted. The initial `1.0.0` version was the owner-approved bootstrap version for this newly established canonical owner.
