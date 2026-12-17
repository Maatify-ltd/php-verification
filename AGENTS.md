# Repository Instructions

Resolve governing authority from this file, [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md), and the [Decision Index](docs/decisions/DECISIONS_INDEX.md), and read the core role/authority, applicability, and task-applicable clauses of [AI Collaboration Workflow](docs/php-engineering-standards/standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) in their full meaning through the context lifecycle (§7.1) and [Standards Adoption Standard §10.1](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md), carrying the accumulated applicable set across material triggers (preserving full coverage when strict release acceptance applies).

For the applicable standards, pinned operational assets, and completed adoption state, use [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md). Normal engineering tasks reconcile locally from the manifest and pinned standards/assets without upstream access ([Standards Adoption Standard §10.1](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md)); Adoption, Upgrade, or Manifest Validation must follow [Standards Adoption Standard §10.2](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md).

Select applicable operational Skills only from the locally pinned paths recorded in `Pinned Operational Assets Set` of [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md), starting with [maatify-standards-context-lifecycle](.agents/skills/maatify-standards-context-lifecycle/SKILL.md) (with link-only Claude adapters under `.claude/skills/` and the deterministic helper at `.agents/helpers/maatify-governance-context.php`).

Durable engineering decisions are discovered through the [Decision Index](docs/decisions/DECISIONS_INDEX.md); read the active decisions that apply before changing a concern they cover.

This repository is an independent, reusable Composer library: it must build and verify standalone with no Host file, and must not depend on Host code, Host configuration or Host data. Host-specific seeds, wiring and migrations belong to the consuming Host. The build baseline is the design in `docs/design.md` and the staged plan in `docs/build-plan.md` (see `DEC-002`); verification commands are added with the package skeleton (Stage 2 of the foundation issue).

Project-specific rules or approved exceptions belong in this file. None are currently recorded.

List any path-scoped `AGENTS.md` files here with the paths they govern. No additional `AGENTS.md` files currently apply.
