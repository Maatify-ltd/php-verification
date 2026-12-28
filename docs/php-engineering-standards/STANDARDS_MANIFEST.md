# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `00b71f00231aaaca820703f40e429093cfebee2c`
- **Adoption Date:** `2026-12-28`
- **Explicit Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below are copied verbatim from the exact Adoption Commit recorded above.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.1.0`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `7.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `7.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

## Resolved Applicable Standards Set

These are the final Stage 2 applicable standards for the two activations at `/`. Candidate standards excluded by their canonical applicability are not listed here.

| Standard ID | Version | Local path | Resolution provenance |
|---|---:|---|---|
| `std-package-building` | `7.3.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | Direct requirement of `composer-package` at `/`; standalone Composer package |
| `std-composer-package` | `11.1.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package root is the Composer package root |
| `std-ci-workflow` | `10.3.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | Direct requirement of `composer-package` at `/`; package CI scope |
| `std-library-presentation` | `7.1.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | Direct requirement of `composer-package` at `/`; standalone reusable package presentation scope |
| `std-testing` | `5.2.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | Direct requirement of `composer-package` at `/`; package testing scope |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package owns manually maintained PHP source |
| `std-php-coding-style` | `1.1.0` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package owns manually maintained PHP code |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | Direct requirement of both active profiles; the package owns durable documentation and governance records |
| `std-public-contract-evolution` | `1.2.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | Direct requirement of both active profiles; the documented public contract is available from source and has a consumer outside this repository |
| `std-decision-governance` | `1.1.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | Direct requirement of `repository-governance` at `/` |
| `std-ai-collaboration-workflow` | `14.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | Direct requirement of `repository-governance` at `/` |
| `std-github-phase-stack-workflow` | `5.1.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | Direct requirement of `repository-governance` at `/` |

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
|---|---|---|---|
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `3d6d2fa486bd1a568e219472d66a3cdfa527d38c23731a51cf5177be115a582c` |
| `skill` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `f37db0afb3f5bfd6ccdb404084eb7c3042b0607a2e3ba05f642b697ebe85c299` |
| `skill` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `138ca28005a1a768b3d6389cf58ed1ee3079f43ff2adb4236eb6db30c2fe88e0` |
| `skill` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `b9656a02d8bb5ab50a08fade597ac87d65fca4c1d1e56ede6a8690dc9aa0d8e1` |
| `skill` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `082d32d14b258857070061ec14ac4a38c7d19b94da917c63ee390a9b8e4e322b` |
| `skill` | `.agents/skills/maatify-contract-verification/SKILL.md` | `.agents/skills/maatify-contract-verification/SKILL.md` | `6f7b90059b85dbe17f8c69971e55bfa407b4107725aed2a4b45f8a186c14749f` |
| `skill` | `.agents/skills/maatify-testing-verification/SKILL.md` | `.agents/skills/maatify-testing-verification/SKILL.md` | `0ea05e3527bce426baf31835c792425ae5ff0d72048e3abec4160be333ecbd5d` |
| `skill` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `ce45de90a2fa4080d572c4ac4bcc684d3d72040f0c071e71d62473e1d67948e8` |
| `skill` | `.agents/skills/maatify-package-development/SKILL.md` | `.agents/skills/maatify-package-development/SKILL.md` | `80b808197e3c7f95dfaa137f5d3240b11a1b129f54c96a6b89f8e0fc6b90edbf` |
| `skill` | `.agents/skills/maatify-release-publication/SKILL.md` | `.agents/skills/maatify-release-publication/SKILL.md` | `ea7f1d20fb0ad0879ed387398618cc811abd7e97382fa48718d7ad285c485c01` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `5c14a650bf7babb708faee1206c0f1a57e60f10cefb1b62a370183a0ec6708e7` |
| `provider-adapter` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `88cd008ffb0ec0d44e4498edd4a1b00b4f2e728c6247e6a3aae44839f051d2cf` |
| `provider-adapter` | `.claude/skills/maatify-standards-adoption-upgrade/SKILL.md` | `.claude/skills/maatify-standards-adoption-upgrade/SKILL.md` | `7bac4536e1f99433df86fb3112134e91bea408229a5537d754f7aaa316910cdf` |
| `provider-adapter` | `.claude/skills/maatify-engineering-execution/SKILL.md` | `.claude/skills/maatify-engineering-execution/SKILL.md` | `5124f1cd18c7f4d7effc51905552ea160e735d222cdea8c8ffc6bbf41e3925d9` |
| `provider-adapter` | `.claude/skills/maatify-lead-engineering-review/SKILL.md` | `.claude/skills/maatify-lead-engineering-review/SKILL.md` | `e1eec4ebc40f96d54ff5ca9f4c3580111c3e8e92d166b4fe03939ad440ff1a96` |
| `provider-adapter` | `.claude/skills/maatify-impact-analysis/SKILL.md` | `.claude/skills/maatify-impact-analysis/SKILL.md` | `421d0852b5c24edc2e0d0d708a6e3eed789e34812ec53e5e1f241f58b9053801` |
| `provider-adapter` | `.claude/skills/maatify-contract-verification/SKILL.md` | `.claude/skills/maatify-contract-verification/SKILL.md` | `bdb2354340537f972a6b7350adafcea702b3c02135abf1a9c060b454e65f79e5` |
| `provider-adapter` | `.claude/skills/maatify-testing-verification/SKILL.md` | `.claude/skills/maatify-testing-verification/SKILL.md` | `738e172f1e28d7a98a4c24b1c1ddada202a453e26af14f2b8d5822f6262ce87a` |
| `provider-adapter` | `.claude/skills/maatify-documentation-verification/SKILL.md` | `.claude/skills/maatify-documentation-verification/SKILL.md` | `cb2a300b75ee1c3b3a4db2bd89de6f8280794d1c2fe5909c8e717ea0beae6217` |
| `provider-adapter` | `.claude/skills/maatify-package-development/SKILL.md` | `.claude/skills/maatify-package-development/SKILL.md` | `b7faf76cf0ca329804ad57827e7bc1618a81d6139e86bd02c900c5b20dc8951b` |
| `provider-adapter` | `.claude/skills/maatify-release-publication/SKILL.md` | `.claude/skills/maatify-release-publication/SKILL.md` | `00171c6e755ac4ae47987858dafc7c155a4a0574676230c3db7c17de8c1815f5` |
| `provider-adapter` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `2b305b1215ed21aba83149d199e4f13c0d4859d958f9d9ad4d5b8c6a321d6597` |
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `128884b90d195a1e593d1bea92e78f5686e99af55fea0bd4b89dce5731187697` |

## Resolution Summary

Stage 1 resolved the two active Profiles at the exact pinned Adoption Commit. Neither extends another (`Extends: None`). `composer-package @ /` contributes 10 direct candidate references and `repository-governance @ /` contributes 5; `std-documentation-lifecycle` and `std-public-contract-evolution` are shared, yielding 13 unique candidates. All 13 candidate references were verified structurally against the exact upstream commit before Stage 2. Stage 2 yields 12 applicable Standards; 1 candidate is excluded (`std-external-provider-verification`).

| Candidate Standard | Activation(s) | Stage 2 result |
|---|---|---|
| `std-package-building` | `composer-package @ /` | Applicable; standalone Composer package repository. |
| `std-composer-package` | `composer-package @ /` | Applicable; the package root is a Composer package. |
| `std-ci-workflow` | `composer-package @ /` | Applicable; package CI scope. |
| `std-library-presentation` | `composer-package @ /` | Applicable; standalone reusable package presentation scope. |
| `std-testing` | `composer-package @ /` | Applicable; package testing scope. |
| `std-external-provider-verification` | `composer-package @ /` | Excluded; the package owns no provider-specific contract (SQL/PDO and MariaDB, and the optional Redis adapters, are provisionable integration services whose lifecycle the tests control, not an external provider contract; reassessed after the Redis layer was added and the exclusion stands). |
| `std-php-source-documentation` | `composer-package @ /` | Applicable; the package owns manually maintained PHP source. |
| `std-php-coding-style` | `composer-package @ /` | Applicable; the package owns manually maintained PHP code. |
| `std-documentation-lifecycle` | both activations | Applicable; the package owns durable documentation and governance records. |
| `std-public-contract-evolution` | both activations | Applicable (§1); the Package Reference documents the public PHP contract as available and installable, and a consumer outside this repository installs it from source. Availability decides applicability, not a release: no version is published, and none is claimed here. `UNPUBLISHED` (§3.2) does not hold for a contract that is available outside the package, and `PROVISIONAL_EXPOSURE` is reserved for an eligible Independent Base, which a package built as a reusable library (`DEC-001`) is not. |
| `std-decision-governance` | `repository-governance @ /` | Applicable; direct governance requirement. |
| `std-ai-collaboration-workflow` | `repository-governance @ /` | Applicable; direct governance requirement. |
| `std-github-phase-stack-workflow` | `repository-governance @ /` | Applicable; direct governance requirement. |

The conditional persistence, SQL, PDO, schema and database-test requirements owned by Package Building are active: the package owns SQL persistence on MySQL/MariaDB through direct PDO (`schema/`). They remain conditional requirements inside already-applicable Standards and are not additional candidate Standards. Their activation brings the persistence-conditioned obligations of the other applicable Standards into scope: real-service Integration verification and Docker Compose provisioning under `std-ci-workflow`, persistence and schema/install Integration coverage under `std-testing`, and database-support claims under `std-composer-package` and `std-library-presentation`.

All 23 operational assets in `Pinned Operational Assets Set` are pinned verbatim from the exact Adoption Commit recorded above (`11` canonical Skills, `11` matching link-only Claude provider adapters, and `1` deterministic helper) with all mandatory Skill dependencies and references satisfied within the pinned set.

Per the Adoption Standard §16.1, the independent diagnostics are `composer-package @ /` — `Resolution Status: VALID`, `Exception State: NONE`; and `repository-governance @ /` — `Resolution Status: VALID`, `Exception State: NONE`. Neither has a deviation or an unresolved adoption decision.

**Local reference closure.** Every relative link inside the pinned files resolves within the pinned set, with three documented non-findings: (1) `COMPOSER_PACKAGE_PROFILE.md` links to `std-external-provider-verification`, the Candidate excluded deterministically at Stage 2, which therefore is not pinned; (2) `LIBRARY_PRESENTATION_STANDARD.md` contains template placeholders (`{REPOSITORY_URL}`, `{DISTRIBUTION_URL}`) and example links to the consuming package's own `README.md`, `CHANGELOG.md`, `LICENSE` and `composer.json`, which are not links into the standards set; (3) `PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md` §8.4 contains example links inside a fenced sample registry (`docs/snapshot-cursor.md`, `docs/decisions/snapshot-cursor.md`, `docs/releases/1.4.0.md`, `docs/reservation-revision.md`, `docs/decisions/reservation-revision.md`), which are not links into the standards set.

**Frozen Version Baseline.** The pinned Profile files are content-identical to the completed `VALID` adoption recorded by `Maatify-ltd/php-persistence` at the same upstream commit: the Git blob of `COMPOSER_PACKAGE_PROFILE.md` is `2f578b162ec6b02e44dce1a3d3d217b81e93b479` (`composer-package` `7.0.0`) and the Git blob of `REPOSITORY_GOVERNANCE_PROFILE.md` is `4ec0c4513b9c49480996bc9e6e0bb48d9639f4ed` (`repository-governance` `4.0.0`). Every pinned Standard and operational asset is byte-identical to its upstream file at the Adoption Commit, so no recorded version names different content.

The overall `Resolution Status` follows §16.2: both independent Activation/Scope results are `VALID`, with no unresolved adoption decision, structural failure or exception, so the aggregate result is `VALID`. This status records a completed selective pinned adoption only and does not claim blanket compliance of the package implementation with every upgraded standard.

## Related Records

- Durable engineering decisions: [Decision Index](../decisions/DECISIONS_INDEX.md).
- Verification entry points of this package: [README — Development and Testing](../../README.md#development-and-testing).
