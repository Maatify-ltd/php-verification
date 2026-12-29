# Decision Index

## Discovery Status

This index is the current discovery surface for durable engineering decisions of this package. Local Owner decisions `DEC-001` to `DEC-012` are recorded and indexed with status `ACTIVE`. The design decisions D1–D22 are recorded in `docs/design.md` (see `DEC-002`).

## Coverage of Decisions Not Recorded Individually

`DEC-002` is the approval reference for the design decisions D1–D22, whose text lives in `docs/design.md`; `DEC-005` records the license under remediation decision D8. Per Decision Governance §2, a choice already represented by an existing canonical contract has no separate record: public surfaces and options (`ReadToken`, `VerificationReadCacheInterface::get`, `consumeReservationSeconds`, `readCacheTtlSeconds`, `CodeKindEnum`, `codeLength`, `issuanceLimits`) are owned by `VERIFICATION_PACKAGE_REFERENCE.md` alone (`DEC-010`), and `docs/design.md` holds their rationale; the PHP matrix and dependency floors by `composer.json` and the CI workflow; and the persistence contract by `schema/`. A new Material Decision gets a new record.

## Identifier Namespace

`DEC-###` identifiers in this repository are **local** to it and are unrelated to any `DEC-###` of the central `php-engineering-standards` repository; a reference to a central decision names that repository explicitly. The pinned Standards text may carry the label `Mutable Candidate Version` for its own version history; that is an upstream matter reported upstream and not edited here.

## Decisions

| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |
|---|---|---|---|---|---|---|---|
| DEC-001 | Independent Reusable Package Under the External Standards Only | ACTIVE | Package development authority / reusability | [DEC-001-independent-reusable-package.md](DEC-001-independent-reusable-package.md) | `docs/php-engineering-standards/STANDARDS_MANIFEST.md`; `composer.json` | None | None |
| DEC-002 | Design Basis D1–D22 Approved for Building, Not for Publication | ACTIVE | Design baseline / build authorization | [DEC-002-design-basis-d1-d22.md](DEC-002-design-basis-d1-d22.md) | [`docs/design.md`](../design.md); [`docs/build-plan.md`](../build-plan.md) | None | None (amended by `DEC-004` for D17(8), by `DEC-011` for the `CHECK` clause of D4 only, and bounded by `DEC-012` for D15) |
| DEC-003 | Repository on Maatify-ltd, Package maatify/php-verification, Namespace Maatify\Verification | ACTIVE | Repository identity / namespace | [DEC-003-repository-org-and-namespace.md](DEC-003-repository-org-and-namespace.md) | `composer.json` (`name`, `autoload`); [`docs/design.md`](../design.md) D5 | None | None |
| DEC-004 | D17(8): Optional Redis Adapters Shipped In-Package (Dormant, `suggest` Only) | ACTIVE | Redis integration packaging | [DEC-004-redis-optional-layer-in-package.md](DEC-004-redis-optional-layer-in-package.md) | [`docs/design.md`](../design.md) §3.2; [`docs/build-plan.md`](../build-plan.md) P7C | None (amends packaging clause of D17 only) | None |
| DEC-005 | Proprietary License, Free by Written Request, Same Wording as the Other Maatify Libraries | ACTIVE | Package license / README License section | [DEC-005-proprietary-license-free-on-request.md](DEC-005-proprietary-license-free-on-request.md) | [`LICENSE`](../../LICENSE); `composer.json` `license`; [`README.md`](../../README.md) | None | None |
| DEC-006 | Independent Read of the Newest Flow of a Scope | ACTIVE | Public contract / state reads | [DEC-006-latest-flow-read.md](DEC-006-latest-flow-read.md) | [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) | None | None |
| DEC-007 | Preparing a Flow Without a Code | ACTIVE | Public contract / eligibility neutrality | [DEC-007-prepare-without-code.md](DEC-007-prepare-without-code.md) | [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) | None | None |
| DEC-008 | Attempts Go On After a Neutral Success | ACTIVE | Public contract / eligibility neutrality / guess budget | [DEC-008-attempts-after-neutral-success.md](DEC-008-attempts-after-neutral-success.md) | [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) | None (amends the budget reset of design §3.7 for a neutral immediate consumption only) | None |
| DEC-009 | No Cleanup After a Failed Commit in `issue` | ACTIVE | Public contract / transaction failure model | [DEC-009-no-cleanup-after-a-failed-commit.md](DEC-009-no-cleanup-after-a-failed-commit.md) | [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) | None (narrows the best-effort release of design §3.2 to failures before the commit) | None |
| DEC-010 | The Package Reference Is the Only Owner of the Public Contract | ACTIVE | Documentation ownership / public contract | [DEC-010-single-owner-of-the-public-contract.md](DEC-010-single-owner-of-the-public-contract.md) | [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) | None | None |
| DEC-011 | A Flow May Hold Another Slot Number While It Is Being Started | ACTIVE | Persistence contract / live-slot constraint | [DEC-011-temporary-slot-while-a-flow-starts.md](DEC-011-temporary-slot-while-a-flow-starts.md) | [`schema/`](../../schema/README.md) | None (amends the `CHECK` clause of D4 only) | None |
| DEC-012 | The Management Search Is Outside Eligibility Neutrality | ACTIVE | Public contract / eligibility neutrality / operational reads | [DEC-012-management-search-outside-neutrality.md](DEC-012-management-search-outside-neutrality.md) | [`VERIFICATION_PACKAGE_REFERENCE.md`](../../VERIFICATION_PACKAGE_REFERENCE.md) | None (bounds D15 for the management search only) | None |
