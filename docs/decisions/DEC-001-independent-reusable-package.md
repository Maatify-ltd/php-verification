# DEC-001 — Independent Reusable Package Under the External Standards Only

- **Decision ID:** `DEC-001`
- **Title:** Independent Reusable Package Under the External Standards Only
- **Status:** `ACTIVE`
- **Date:** `2026-12-17`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Package development authority / reusability
- **Canonical Contract / Current Owner:** `docs/php-engineering-standards/STANDARDS_MANIFEST.md`; `composer.json`
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The library replaces earlier project-bound implementations of verification codes. The Owner had to fix whether it is built for one project or as a reusable library.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> في حاجه مهمه لازم تعرف اننا بنعمل مكتبه قابله لاعادة الاستخدام / مش بنعمل مكتبه على قد مشروع / ومينفعش نقول ان في حالة الباسورد اتعامل بنفسك في المشروع لازم حل برمجي يحل المشكلة

### English Translation

> A very important point: we are building a reusable library, not a library sized for one project; and we cannot say "for the password case, handle it yourself in the project" — a programmatic solution in the library must solve the problem.

### Owner Confirmation

The Owner stated this in the working session of 2026-12-17 (design review of the library). It is recorded here from that message; no further wording is supplied.

---

## Rationale

A library bound to one project would force every other consumer to re-solve the same recurring problems by hand, which the Owner rejected in the source text above. Building and verifying it standalone, under the external Standards only, keeps the package reusable and keeps Host code, configuration and data out of its contract.

---

## Consequences

- The package is built and verified standalone with no Host file, and depends on no Host code, configuration or data.
- Only the external `php-engineering-standards`, pinned in the Manifest, govern it.
- A recurring consumer need is solved inside the library by a programmatic mechanism, not delegated to the consumer as a manual pattern.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication or version numbers, and it does not change a runtime contract by itself.
