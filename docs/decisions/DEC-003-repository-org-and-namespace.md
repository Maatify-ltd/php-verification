# DEC-003 — Repository on Maatify-ltd, Package maatify/php-verification, Namespace Maatify\Verification

- **Decision ID:** `DEC-003`
- **Title:** Repository on Maatify-ltd, Package maatify/php-verification, Namespace Maatify\Verification
- **Status:** `ACTIVE`
- **Date:** `2026-12-17`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Repository identity / namespace
- **Canonical Contract / Current Owner:** `composer.json` (`name`, `autoload`); [`docs/design.md`](../design.md) D5
- **Supersedes:** None
- **Superseded By:** None

---

## Context

A new package replaces earlier verification code under the same vendor namespace and needed a fixed identity.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> D5: اسم الحزمة `maatify/php-verification` والـ namespace `Maatify\Verification\`.

### English Translation

> D5: the package is named `maatify/php-verification` with the namespace `Maatify\Verification\`.

### Owner Confirmation

D5 is an Owner-approved decision recorded in the design (approved as part of D1–D22 on 2026-12-17). On 2026-12-17 the Owner also directed that the local working copy live at `/Users/mohamedabdulalim/MEGA/Maatify-ltd/php-verification`, tracking the remote `Maatify-ltd/php-verification`.

---

## Rationale

A fixed vendor, package name and namespace let the new package replace earlier verification code under the same namespace without ambiguity, and keep the repository, Composer name and namespace consistent for every consumer.

---

## Consequences

- The repository is `Maatify-ltd/php-verification` (public) and the Composer name is `maatify/php-verification`.
- The library is pre-release and has no earlier consumer or contract, so no older package is assumed and `composer.json` declares no `conflict` entry.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication or version numbers, and it does not change a runtime contract by itself.
