---
name: maatify-contract-verification
description: Compare affected interfaces, behavior and public guarantees with the exact governing baseline when code or external contracts change.
---

# Contract Verification

1. Use AI Collaboration §13.2 to inspect the changed operation and affected callers. Open the governing contract and authorized comparison snapshot. Compare types, signatures, results, errors, ownership, state boundaries and observable behavior across implementations and unchanged callers.
2. For a published consumer contract read Public Contract Evolution §§3–4. When inspecting adopted Standards read the Manifest and Adoption §16 for pinned identity and baseline evidence. When changing a canonical Standard in the central source use Versioning Policy §§3 and 5.
3. Tie material discrepancies to the governing clause and observed path. Give the Lead unresolved evidence or out-of-scope fixes. Establish evidence separately for signatures and observable semantics.

- Invoke `maatify-testing-verification` when behavioral guarantees require executable evidence.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.2`

## Conditional references

- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#3`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#4`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16`
- `standards/governance/STANDARD_VERSIONING_POLICY_AR.md#3`
- `standards/governance/STANDARD_VERSIONING_POLICY_AR.md#5`

## Conditional Skills

- `maatify-testing-verification`
