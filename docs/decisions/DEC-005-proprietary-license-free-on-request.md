# DEC-005 — Proprietary License, Free by Written Request, Same Wording as the Other Maatify Libraries

- **Decision ID:** `DEC-005`
- **Title:** Proprietary License, Free by Written Request, Same Wording as the Other Maatify Libraries
- **Status:** `ACTIVE`
- **Date:** `2026-12-21`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Package license and the License section of the README
- **Canonical Contract / Current Owner:** [`LICENSE`](../../LICENSE); the `license` field of `composer.json`; the `## License` section of [`README.md`](../../README.md)
- **Supersedes:** None
- **Superseded By:** None

---

## Context

`composer.json` declares `"license": "proprietary"` and `LICENSE` requires prior written authorization or a written license agreement. The README had to say how a consumer obtains that authorization (remediation decision D8, issue #30). The Lead proposed asking for a project name and purpose of use with each request.

---

## Decision

### Owner-Approved Source Text (Arabic Original)

> الرخصه بنفس الاسلوب المعتمد لكل المكتبات اللي بتقول ان ينفع تحصل عليها مجانيه بعد المراسله والمفروض في توضيح للكلام دا
> انا محدد الكلام دا قبل كدا
> شوف اي مستودع بنفس الشروط

### English Translation

> The license follows the same approved style as all the libraries that say it can be obtained free after contacting us, and the text should explain this. I specified this before. Look at any repository with the same terms.

### Owner Confirmation

The Owner stated this in the working session of 2026-12-21. The README License section was then taken from the `maatify/php-persistence` repository, whose `LICENSE` file is identical to this one. The decision was recorded on issue #30 (comment 7906529748).

---

## Rationale

All Maatify libraries that are free by written request use one license text and one README wording, so consumers meet the same terms and the same request process everywhere. Reusing the established wording avoids a package-specific variant, and the proposed project-name and purpose fields are not part of that wording.

---

## Consequences

- The README License section states: proprietary; written authorization from Maatify Ltd. before use, subject to the exceptions in `LICENSE`; a free written license is requested from `support@maatify.dev`, naming the organization if applicable and an email address for security advisories and critical update notices.
- `LICENSE` is unchanged. No project name or purpose of use is requested.

---

## Boundaries & Non-Goals

This decision does not change the terms of `LICENSE`, does not authorize publication or a release, and does not apply to other repositories.
