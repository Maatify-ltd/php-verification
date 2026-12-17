---
name: maatify-standards-context-lifecycle
description: Resolve and reconcile the authoritative local Standards and Decisions when planning, executing, reviewing, resuming, or handling material remediation.
---

# Standards Context Lifecycle

1. Establish the authoritative state for your role, and settle the environment, the governed root and the kind of work before running anything. A Local Executor verifies the Git root, the exact starting or comparison state, tree/index and owned scope. A Lead working from Chat starts from the owning Issue/PR and its current state, verifies repository identity, remote and exact refs, and reads the governed scope's own files at that exact ref. Claim only what your access actually proves; do not assert a local worktree, index or command run you did not perform, and ask the Executor only for local facts your access cannot establish. On re-entry recover the authoritative handoff and compare it with the current Git/PR state from the record and the remote refs.
2. Read repository `AGENTS.md` and the instructions at affected scopes, including a nested governed root's own `AGENTS.md`. Apply AI Collaboration §7.1 and take the Standards context from the governed scope's own authority: where it uses a completed Selective Adoption, from its `STANDARDS_MANIFEST.md` and the Standards and assets it records, read at that consumer's exact pinned ref and never replaced by latest upstream; where it is the canonical Standards source, from the current applicable local canonical Standards, which have no consumer Manifest; otherwise from its own authoritative bootstrap. In a selective adoption read Adoption §10.1 for the normal task path, and §16 when a resolution state has to be judged; reach for §10.2 only during Adoption, Upgrade or Manifest Validation. Open the applicable sections by their full meaning rather than reloading whole files, and carry the accumulated applicable set forward.
3. Use a mechanical check only where it applies, and reuse mechanical evidence that is still valid for this step. Where the repository uses the pinned helper, the topology is supported and you can run it, execute `php .agents/helpers/maatify-governance-context.php --root="$(git rev-parse --show-toplevel)"` from the root, using the recorded Local Path if relocated. A supported failure or a missing required input stops the affected step and is reported with its diagnostic. A result proves only what that mode inspects and is never semantic acceptance under Adoption §16. Where the helper is unavailable or does not support the topology, use the direct contract path for the governed root and let the kind of work decide what is required, as Adoption §16 sets out: a normal task reconciles under §10.1, while Adoption, Upgrade or Manifest Validation runs §10.2 and §16.6 in full. An unsupported invocation is not a finding against the adoption itself.
4. Read the applicable ACTIVE Decisions via the local Decision Index under Decision Governance §7. At a material trigger reconcile the union of previous and current affected paths, concerns, contracts and decisions. Carry it forward in the existing work record. Use AI Collaboration §5.8.1 to resolve incomplete or conflicting evidence.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#7.1`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#5.8.1`
- `standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md#7`

## Conditional references

- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#10.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#10.2`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16`
