---
name: maatify-strict-release-acceptance
description: Conduct direct, strict Lead acceptance at an exact SemVer RC or Stable target using the canonical release gates.
---

# Strict Release Acceptance

- Require `maatify-standards-context-lifecycle`. Reuse the current reconciliation when its evidence still covers this step.

1. Establish the exact candidate commit, tree and scope. Apply AI Collaboration §13.1.2 fresh, including Standards-First review in each gate, its coverage matrix and its verdict contract. Resolve applicable local Decisions. If evaluating adopted governance, use Adoption §16 separately.
2. Inspect the candidate and evidence directly per gate. For a package release use CI Workflow §§2.4–2.7 at their applicable release boundaries. Use the owning release contracts for other artifact types.
3. Apply finding triage and reconciliation under §13.1.2. Confirm final candidate and evidence freshness under §13.1.3. Record separate RC and Stable decisions against exact targets and apply the release authority boundary.

- Invoke `maatify-contract-verification` when a release gate requires verification of interfaces or public guarantees.
- Invoke `maatify-testing-verification` when a release gate requires behavioral evidence.
- Invoke `maatify-documentation-verification` when a release gate requires claims or examples to be checked.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.1.2`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.1.3`

## Conditional references

- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.4`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.5`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.6`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.7`

## Required Skills

- `maatify-standards-context-lifecycle`

## Conditional Skills

- `maatify-contract-verification`
- `maatify-testing-verification`
- `maatify-documentation-verification`
