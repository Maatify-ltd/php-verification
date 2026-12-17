---
name: maatify-impact-analysis
description: Trace direct and downstream effects of a proposed change before implementation or review, including affected unchanged boundaries.
---

# Impact Analysis

1. Establish the closed scope under AI Collaboration §5.5. Trace definitions, interfaces, implementations, normal and alternate callers, registration, shared state and transitive consumers. Follow the edges to affected unchanged files and compare old and proposed success, failure and cleanup paths.
2. When the Lead is planning or a change makes a material path newly reachable, apply §3.2.7 and check duplication, ordering, retry, replay and concurrency as relevant. If sequencing work units, use Phase Stack §3.1.
3. Separate verified effects and open gaps. Bring expanded concerns back to context reconciliation. Apply §§5.8.1 and 13.1.4 when an evidenced conflict or out-of-scope finding needs escalation.

- Invoke `maatify-contract-verification` when an affected interface, behavior or published guarantee needs checking.
- Invoke `maatify-testing-verification` when affected behavior needs executable evidence.
- Invoke `maatify-documentation-verification` when an affected claim or example needs checking.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#5.5`

## Conditional references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#3.2.7`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#5.8.1`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.1.4`
- `standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md#3.1`

## Conditional Skills

- `maatify-contract-verification`
- `maatify-testing-verification`
- `maatify-documentation-verification`
