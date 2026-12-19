# Decision Index

## Discovery Status

This index is the current discovery surface for durable engineering decisions of this package. Local Owner decisions `DEC-001` to `DEC-004` are recorded and indexed with status `ACTIVE`. The design decisions D1–D22 are recorded in `docs/design.md` (see `DEC-002`).

## Decisions

| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |
|---|---|---|---|---|---|---|---|
| DEC-001 | Independent Reusable Package Under the External Standards Only | ACTIVE | Package development authority / reusability | [DEC-001-independent-reusable-package.md](DEC-001-independent-reusable-package.md) | `docs/php-engineering-standards/STANDARDS_MANIFEST.md`; `composer.json` (when created) | None | None |
| DEC-002 | Design Basis D1–D22 Approved for Building, Not for Publication | ACTIVE | Design baseline / build authorization | [DEC-002-design-basis-d1-d22.md](DEC-002-design-basis-d1-d22.md) | [`docs/design.md`](../design.md); [`docs/build-plan.md`](../build-plan.md) | None | None |
| DEC-003 | Repository on Maatify-ltd, Package maatify/php-verification, Namespace Maatify\Verification | ACTIVE | Repository identity / namespace | [DEC-003-repository-org-and-namespace.md](DEC-003-repository-org-and-namespace.md) | `composer.json` (when created); [`docs/design.md`](../design.md) D5 | None | None |
| DEC-004 | D17(8): Optional Redis Adapters Shipped In-Package (Dormant, `suggest` Only) | ACTIVE | Redis integration packaging | [DEC-004-redis-optional-layer-in-package.md](DEC-004-redis-optional-layer-in-package.md) | [`docs/design.md`](../design.md) §3.2; [`docs/build-plan.md`](../build-plan.md) P7C | None (amends packaging clause of D17 only) | None |
