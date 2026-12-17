# Maatify PHP Runtime Security Standard

## Standard Metadata

- **Standard ID:** `std-php-runtime-security`
- **Standard Version:** `1.0.0`
- **Standard Version Format:** `MAJOR.MINOR.PATCH`
- **Version Status:** `OWNER-APPROVED BOOTSTRAP VERSION`

This Standard defines the canonical PHP interpreter security patch floors, security-policy freshness obligations, and deployable Project Host runtime PHP security contract for the Maatify ecosystem.

It does **not** govern `composer.json` public compatibility declarations (owned by `std-composer-package`), automated package CI mechanics (owned by `std-ci-workflow`), or Project Host UI/API/BFF delivery architecture (owned by `std-project-application-architecture`).

---

## 1. Applicability

This Standard applies to any Maatify PHP Scope that owns either:

1. Automated CI or release qualification for a standalone reusable PHP Composer package or extractable Base Module Artifact Root; or
2. Production or deployable runtime execution environments (including Web/SAPI, CLI, Workers, and Scheduled Jobs) of a Deployable Project Host.

It does **not** apply to a Host-specific, non-extractable Project-Aware Scope that neither owns an independent Package/Base Artifact CI boundary nor owns the Host root runtime; such a Scope does not acquire Package CI obligations through Profile inheritance, while the enclosing Host root remains governed on `/`.

---

## 2. Canonical PHP Security Patch Floors

This section is the single canonical source of per-minor PHP security patch floors across `std-ci-workflow` and Deployable Project Hosts. Other Standards MUST reference this section and MUST NOT restate or duplicate a separate numeric floor table.

| PHP minor | Minimum accepted patch | Rejected |
|---|---|---|
| 8.4 | 8.4.28 | 8.4.0 through 8.4.27 |
| 8.5 | 8.5.13 | 8.5.0 through 8.5.12 |

Basis: the official `php.net` security releases PHP 8.4.28 and PHP 8.5.13 published on 19 November 2026.

Rules:

- A floor changes only by a revision of this Standard backed by an official `php.net` security release.
- A security advisory that is not accompanied by a released corrected `php.net` patch does not create a numeric floor and MUST NOT be encoded as one.
- A PHP minor absent from the table has no canonical numeric floor. Qualifying a Stable release on such a minor requires verifying the actual Stable patch against applicable official `php.net` security advisories and corrected releases for that branch, running applicable compatibility checks, and recording the interpreter version and official evidence. A higher version number alone does not establish coverage of fixes made in an earlier branch. Package or Host evidence does not create or override a canonical floor.
- PHP prereleases (Alpha, Beta, RC, Dev) MUST NOT satisfy Stable security qualification.
- End-of-life (EOL) PHP branches without active official `php.net` security support MUST NOT be treated as security-qualified for new CI qualification or Host production runtime.
- A repository MUST NOT lower or waive a canonical floor through local configuration.

---

## 3. Deployable Project Host Runtime Contract

A Deployable Project Host that owns its execution environments is responsible for ensuring that no applicable PHP runtime environment runs an interpreter below the canonical security floor.

Rules:

- The Host MUST verify and enforce compliance with §2 across **all applicable execution environments** (including Web/SAPI, CLI, Workers, and Scheduled Jobs) before deployment and at runtime, failing closed when the interpreter is below the canonical floor, on an EOL branch, or cannot be verified.
- This Standard standardizes the security contract, not the implementation mechanism. Choice of enforcement mechanism (such as container base images, runtime PHP version guards, deployment preflight checks, or CI/CD gates) remains Host-specific.
- Host runtime security obligations MUST NOT be transferred to the public `require.php` compatibility constraints of reusable libraries.
- Hosts own timely operational reconciliation and remediation of existing runtime environments according to risk, even when no application feature release is scheduled; operational cadence remains Host-specific.

---

## 4. Security Policy Freshness & Evidence Binding

Normal development uses the repository's locally pinned Standards snapshot without requiring per-job or runtime network access, floating references, or automatic consumer upgrades.

This Standard distinguishes three separate states:

1. **Pinned Standards Compliance:** Verification that a candidate satisfies the repository's locally pinned `std-php-runtime-security` snapshot.
2. **Current Security-Policy Qualification:** Verification that a candidate or Host runtime satisfies an exact current Owner-approved canonical `std-php-runtime-security` snapshot.
3. **Historical Release Qualification:** Immutable point-in-time qualification evidence bound to an already-published tag or release under the security policy that was canonical at its release boundary.

Rules:

- Before **Release Qualification / Owner Release Authorization / Publication** of a reusable package and before **Host pre-deploy acceptance**, the repository MUST reconcile its pinned `std-php-runtime-security` against an exact current Owner-approved canonical snapshot (performing a reviewed Standards Upgrade when behind). Stale pinned compliance MUST NOT be presented as Current Security-Policy Qualification.
- Every qualification record MUST bind to the exact candidate identity and record both the actual PHP interpreter version and the exact security-policy snapshot/floors against which it was qualified.
- If the canonical security policy changes between Release Qualification, Owner Release Authorization, and Publication, qualification validity MUST be re-evaluated before Publication, with renewed qualification and authorization obtained as required.
- Historical qualification evidence, published tags, and released artifacts MUST NOT be rewritten retroactively.

---

## 5. Version History

### `1.0.0`

- Issue #229 (`DEC-064`): `OWNER-APPROVED BOOTSTRAP VERSION` established by Owner decision on 2026-12-01 (`#issuecomment-7295467573`). Extracts canonical PHP security patch floors (`8.4.28`, `8.5.13`), absent-minor/prerelease/EOL rules, mechanism-neutral Deployable Project Host runtime security obligations, and security-policy freshness/evidence binding as a dedicated canonical Standard composed by `composer-package` and `project-host`.
