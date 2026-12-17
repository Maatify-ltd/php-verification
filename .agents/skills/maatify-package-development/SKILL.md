---
name: maatify-package-development
description: Route creation and development of an actual Composer library to its owning contracts and existing Skills, from foundation through verification to the release boundary.
---

# Package Development

- Require `maatify-standards-context-lifecycle`. Reuse the current reconciliation when its evidence still covers this step.

1. **Kind and scope.** Name the artifact, its owner, the governed root, the authorized scope and the actual kind of work from the work record, the local applicable Standards and the applicable ACTIVE Decisions, and branch on them before opening any Package or Composer clause. An ordinary library follows this procedure. An eligible or potential Independent Base, or a Host consuming one, uses `maatify-independent-base-development` where it applies. An ordinary Host, an Embedded Base, a Slim or Project-Aware artifact continues under its own governing contract and role path, without this concern and without forcing the Independent Base Skill. Keep the generic Package obligations at an actual extractable Base root where they apply; do not imply an exemption. An ordinary library gets no deferral or provisional exposure from the Independent Base path merely because it is unpublished. Use Composer §§2–3 and Package Building §§1–3 to fix the artifact and its contract. When the recorded Manifest no longer covers the actual facts, stop the affected step under Adoption §10.1 and report the mismatch and the required adoption under §16; skip no newly applicable obligation and upgrade nothing implicitly. Use `maatify-standards-adoption-upgrade` only for an actual authorized Adoption, Upgrade or Manifest Validation.
2. **Foundation, design and dependencies.** Take identity, files, namespace and structure from Package Building §§1–4. Use §5 to select the responsibilities the change really has and open the owning section for each one, such as §6 for schema and SQL ownership or §10 for repository behavior, with Composer §§7, 13–17 and 24–25. Complexity or artifact type alone never imposes a database, service, adapter, DTO or container wiring, and never forbids a justified one; add only actual responsibilities under §5. Keep the baseline of §25 for every library, the realistic consumer workflow and public outcome and the global timezone invariant, even without persistence; the transaction, concurrency and clock specifics follow the actual behavior. Consume a shared capability when the need and eligibility call for it under Package Building §§2 and 11 and Composer §§15 and 17, whether or not the artifact owns the shared implementation, and check non-duplication and the verified floor there. Read the owning section instead of restating it.
3. **Contract and consumption.** Always check the actual behavior and error boundaries against the change. Apply Public Contract Evolution §§1 and 3–5 only where they apply to the actual published or supported exposed contract, even without a known consumer or a tag; an API that merely looks public in a wholly unpublished, unexposed scope does not establish exposure, and excluded Public Contract Evolution is not loaded to decide ordinary work. When it becomes applicable but is absent from the recorded set, Step 1 stops and reconciles. Compare the behavior first. Where a reasonable safe compatible alternative exists, implement it on the existing contract; where the change is BREAKING_REQUIRED, use the governed replacement or coexistence path and no gratuitous deprecation. Deprecation, retirement and publication duties belong to Public Contract Evolution §§6–11 at their own boundaries. Import no exception meant for another artifact kind and change no consumer without authority.
4. **Verification and use.** Follow Package Building §§21–23, Testing §§3.4 and 4 and CI Workflow §§2.2–2.3 and 5–9 by effect. Keep the actual Consumer Verification Harness from two clean states and the full applicable verification at the real boundaries; do not run every matrix for a micro-fix. For the runtime and security floors follow PHP Runtime Security §§2 and 4 as applicable, and keep the split: Composer §§15 and 17 govern the technical PHP and dependency constraints, CI Workflow §§5–7.1 govern the applicable validation, compatibility and security-floor verification, and PHP Runtime Security §§2 and 4 own the floors and their freshness, with no copied table, no security-driven automatic narrowing of the PHP requirement and no inferred constraint. Check PHP Coding Style §§4–5 and PHP Source Documentation §§4–10 for the affected source. When the artifact owns a provider-specific contract, apply External Provider Verification §§1 and 3–5 to that ownership and the existing separation of deterministic and authorized live verification, with no new provider procedure. Keep docs, examples and consumer use correct under Library Presentation §§3, 6, 10, 12 and 14.2, without a cosmetic release preparation for each change.
5. **Release boundary.** Daily development is not release preparation or qualification. At an actual authorized release boundary follow CI Workflow §§2.4–2.7, Library Presentation §14 and the applicable Composer release clauses. This Skill grants no tag, publication or release authority.

- Invoke `maatify-engineering-execution` when executing an authorized package change.
- Invoke `maatify-lead-engineering-review` when the Lead plans or reviews work in this scope.
- Invoke `maatify-impact-analysis` when a change reaches consumers, dependencies or a shared contract.
- Invoke `maatify-contract-verification` when a public API, behavior or error boundary changes.
- Invoke `maatify-testing-verification` when changed behavior needs executable evidence.
- Invoke `maatify-documentation-verification` when a doc, a claim or an example changes.
- Invoke `maatify-independent-base-development` when the artifact is or may qualify as an Independent Base, or a Host consumes one, and not for an ordinary Host or an Embedded Base.
- Invoke `maatify-standards-adoption-upgrade` when an actual Adoption, Upgrade or Manifest Validation is authorized.
- Invoke `maatify-strict-release-acceptance` at an actual RC or Stable boundary under the existing release authority.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#7.1`

## Conditional references

- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#10.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#2`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#3`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#7`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#13`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#14`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#15`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#16`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#17`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#24`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#25`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#1`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#2`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#3`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#4`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#5`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#6`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#10`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#11`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#21`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#22`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#23`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#24`
- `standards/packages/PACKAGE_BUILDING_STANDARD.md#25`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#1`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#3`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#4`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#5`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#6`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#7`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#8`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#9`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#10`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#11`
- `standards/testing/TESTING_STANDARD.md#3.4`
- `standards/testing/TESTING_STANDARD.md#4`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.2`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.3`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.4`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.5`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.6`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.7`
- `standards/packages/CI_WORKFLOW_STANDARD.md#5`
- `standards/packages/CI_WORKFLOW_STANDARD.md#6`
- `standards/packages/CI_WORKFLOW_STANDARD.md#7`
- `standards/packages/CI_WORKFLOW_STANDARD.md#7.1`
- `standards/packages/CI_WORKFLOW_STANDARD.md#8`
- `standards/packages/CI_WORKFLOW_STANDARD.md#9`
- `standards/php/PHP_RUNTIME_SECURITY_STANDARD.md#2`
- `standards/php/PHP_RUNTIME_SECURITY_STANDARD.md#4`
- `standards/php/PHP_CODING_STYLE_STANDARD.md#4`
- `standards/php/PHP_CODING_STYLE_STANDARD.md#5`
- `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md#4`
- `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md#5`
- `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md#6`
- `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md#7`
- `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md#8`
- `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md#9`
- `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md#10`
- `standards/integrations/EXTERNAL_PROVIDER_VERIFICATION_STANDARD.md#1`
- `standards/integrations/EXTERNAL_PROVIDER_VERIFICATION_STANDARD.md#3`
- `standards/integrations/EXTERNAL_PROVIDER_VERIFICATION_STANDARD.md#4`
- `standards/integrations/EXTERNAL_PROVIDER_VERIFICATION_STANDARD.md#5`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#3`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#6`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#10`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#12`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14.2`

## Required Skills

- `maatify-standards-context-lifecycle`

## Conditional Skills

- `maatify-engineering-execution`
- `maatify-lead-engineering-review`
- `maatify-impact-analysis`
- `maatify-contract-verification`
- `maatify-testing-verification`
- `maatify-documentation-verification`
- `maatify-independent-base-development`
- `maatify-standards-adoption-upgrade`
- `maatify-strict-release-acceptance`
