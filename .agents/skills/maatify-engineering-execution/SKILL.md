---
name: maatify-engineering-execution
description: Implement an authorized change against the governing contract with proportional checks and evidence tied to the delivered content.
---

# Engineering Execution

- Require `maatify-standards-context-lifecycle`. Reuse the current reconciliation when its evidence still covers this step.

1. Verify the assignment, owning clauses, observable outcome and preserved invariants. Apply AI Collaboration §5.2 to the facts before editing.
2. Implement the smallest complete change that addresses the cause. Reuse applicable implementation paths and inspect affected failure and unchanged paths. On material conflict or insufficient authoritative evidence apply §5.8.1 and preserve the last safe state.
3. Check the staged or committed patch under §13.2, run the applicable boundary under Phase Stack §6, and tie evidence to the checked content under §13.1.3.

- Invoke `maatify-impact-analysis` before changing a path with material effects.
- Invoke `maatify-contract-verification` when an affected interface, behavior or published guarantee needs checking.
- Invoke `maatify-testing-verification` when affected behavior needs executable evidence.
- Invoke `maatify-documentation-verification` when an affected claim or example needs checking.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#5.2`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.1.3`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.2`
- `standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md#6`

## Conditional references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#5.8.1`

## Required Skills

- `maatify-standards-context-lifecycle`

## Conditional Skills

- `maatify-impact-analysis`
- `maatify-contract-verification`
- `maatify-testing-verification`
- `maatify-documentation-verification`
