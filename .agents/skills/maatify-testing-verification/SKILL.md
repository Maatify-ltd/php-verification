---
name: maatify-testing-verification
description: Inspect assertions, fixtures, coverage and negative controls for changed behavior and affected boundaries, including applicable RED/GREEN.
---

# Testing Verification

1. Read Testing §§4–5. Inspect test bodies, fixture construction and assertions. Trace material assertions to observable effects and check that positive and negative controls detect different outcomes.
2. Select checks for relevant normal, failure, edge and side-effect paths across changed and unchanged entry points. For an established regression apply Testing §4.5, including exact-baseline RED/GREEN when safe and the canonical constraint path when it cannot be reproduced.
3. Use Phase Stack §6 for affected versus full checks, and bind the evidence to the tested content under AI Collaboration §13.1.3. For a micro-change derive the applicable checks from the actual effect.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/testing/TESTING_STANDARD.md#4`
- `standards/testing/TESTING_STANDARD.md#5`
- `standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md#6`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.1.3`

## Conditional references

- `standards/testing/TESTING_STANDARD.md#4.5`
