---
name: maatify-standards-adoption-upgrade
description: Route an actual Standards Adoption, Upgrade or Manifest Validation of a governed root to its exact source and applicable Adoption contract clauses.
---

# Standards Adoption and Upgrade

- Require `maatify-standards-context-lifecycle`. Reuse the current reconciliation when its evidence still covers this step.

1. **Operation and authority.** Name the operation from the authorized work record and keep it apart from the daily lifecycle. A normal task reconciles under Adoption §10.1 from the recorded Manifest and pinned local files: no re-resolution, no upstream fetch. Only an actual Adoption, Upgrade or Manifest Validation continues under §10.2. Name the real governed root from its own artifact and `AGENTS.md`, never the first Manifest found and never every Activation as a root. Fix the exact source the operation uses: the proposed Adoption Commit for Adoption, the recorded `Adoption Commit` for Manifest Validation, the proposed new commit for Upgrade. For a first adoption without a completed Manifest, use the bootstrap and the authorized source; reading a Skill from that exact source under the assignment is neither a local installation claim nor permission to fetch in a normal task.
2. **Resolve the adoption.** Follow Adoption §§3–8, §10.2 and §16.6 for the Control Set, the Profile Activations and their Scopes, Stage 1 with candidate integrity before Stage 2, canonical applicability per Activation, the final set and local reference closure. Do not copy an excluded Standard to close a link, treat inheritance as an applicability verdict, or invent a baseline or authority.
3. **Prepare the pinned adoption.** Follow §§9, 9.1 and 12 for the record. For an Upgrade follow §12.1: determine only the pinned difference, and keep the previous valid adoption until the new result is VALID under §16.5. Select optional Operational Assets with their dependencies, applicable references, raw SHA-256 and the exact same-commit default; an alternate source only under the existing exception. Review the Frozen Version Baseline under the current contract (§5.1.1) without an automatic freeze or version bump. Add no Draft Manifest, field, support set or bulk migration.
4. **Verify and judge.** Follow §§16.1–16.7. Diagnose each Activation separately from the Overall Status and the Exception State, and never hide INVALID behind an Owner Decision or an exception. The pinned helper is a mechanical aid only: use the mode and source that fit, the direct contract route where the topology is unsupported, and never skip a failing supported invocation or a missing input. Complete §16.6 in practice for the authorized operation; mechanical VALID does not replace it.
5. **Deliver.** Record the outcome and evidence references in the existing work record. Stop on a source or decision mismatch or gap. Write no canonical Manifest for an incomplete state and run no full resolution in a normal task.

- Invoke `maatify-engineering-execution` when executing an authorized adoption or upgrade change.
- Invoke `maatify-lead-engineering-review` when the Lead plans or reviews this operation.
- Invoke `maatify-impact-analysis` when the change reaches pinned assets, other governed roots or shared contracts.
- Invoke `maatify-testing-verification` when behavior of a changed asset needs executable evidence.
- Invoke `maatify-documentation-verification` when a claim or example about the adoption changes.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#7.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#10.1`

## Conditional references

- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#3`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#4`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#5.1.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#6`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#7`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#7.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#8`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#9`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#9.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#10.2`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#12`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#12.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16.2`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16.3`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16.4`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16.5`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16.6`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16.7`

## Required Skills

- `maatify-standards-context-lifecycle`

## Conditional Skills

- `maatify-engineering-execution`
- `maatify-lead-engineering-review`
- `maatify-impact-analysis`
- `maatify-testing-verification`
- `maatify-documentation-verification`
