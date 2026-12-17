---
name: maatify-release-publication
description: Route preparation, qualification, publication and post-publication verification of an actual Composer library release to its owning contracts and existing Skills.
---

# Release Publication

- Require `maatify-standards-context-lifecycle`. Reuse the current reconciliation when its evidence still covers this step.

1. **Dispatch and authority.** Dispatch first by the actual authorized concern and artifact, from the work record, the local applicable Standards and the applicable ACTIVE Decisions, before asking for any release-specific input or opening a Package release clause. Ordinary integration, and any scope that is not a library or an applicable Artifact, exits to its own role or concern path and owning contract, with no manufactured target or channel and no Package-only Standard loaded. An ordinary task runs no Stage 1/Stage 2, prepares no release, and keeps only its local reconciliation; this restricts no ordinary Git fetch. For actual authorized release work, resume at the stage its exact evidence reaches (preparation, qualification, publication or post-publication verification) and never repeat an earlier stage merely because the procedure lists five steps; a PAV-only follow-up repeats no preparation, integration, Tag, Release or qualification. Fix the artifact, its owner, the governed root, the exact package, target and SHA and the approved Composer channel for that stage, and stop on the absence of a real prerequisite. A Release Target or its Preparation is not a Publication State, and no claim of publication or support precedes the fact under Library Presentation §§3, 8.1.1 and 14. RC and Stable follow AI Collaboration §13.1.2 and the Lead's `maatify-strict-release-acceptance` at their exact boundary; do not impose it on every task or on a target outside RC and Stable, and do not turn it into executor self-acceptance. When the recorded Manifest no longer covers the actual facts, stop the affected step under Adoption §10.1 and report the mismatch and the required adoption under §16; use `maatify-standards-adoption-upgrade` only for an actual authorized Adoption, Upgrade or Manifest Validation.
2. **Prepare the candidate.** Apply Library Presentation §§6, 8.1.1, 14, 15 and 20.1–20.2 with Composer §§12, 17, 24 and 26 by the actual state. For a package with a published Stable line, §14.6 owns Major selection: preserve the current Major whenever the intended change can reasonably be delivered compatibly, and use a Major only for a genuine breaking change that cannot be contained; apply Public Contract Evolution only where it applies, preferring additive options on an existing contract before replacement, and bump or deprecate for no cleanup alone. Impose no earlier Major on a first-ever Stable target. Apply Public Contract Evolution to a supported contract that is actually published or exposed, including retirement and distribution under §§8–11 at their boundaries. For a first Stable only, §14.1 applies. Default path (§14.1.1): the actually published exact RC of the intended Stable, then the Consumer Verification Harness on that RC after its publication, then Real Host Validation on that same RC in at least two independent real Hosts, where a fixture, a Harness run or another environment of one Host is not a second Host. An exception (§§14.1.2–14.1.3) covers only the specific unmet RC or Host requirements, each expressly, with exact-target Owner approval, an ACTIVE indexed library-local Decision in place before Final Release Acceptance and qualification, and risk evidence; it is no general waiver, and no excepted step is recorded as PASS. When the published-RC Harness proof is unavailable, prove the Stable candidate's consumption under §14.1.2. Keep the §14.1.4 controls in both paths; an exception does not waive the Consumer Verification Harness, Full Applicable CI, RAV, strict Lead acceptance or dependency stability, and it does not authorize publication. An RC release is not itself subject to the first-Stable gate and may serve as its evidence. Never escalate development consumption into publication.
3. **Qualify, then authorize.** Follow AI Collaboration §§13.1.2–13.1.3 with CI Workflow §§2.4–2.5: direct Lead acceptance of the final state before integration where it applies, then the Owner-authorized merge and reconciliation, then the actual selected main SHA and exact target with Full Applicable CI and RAV on that same SHA and target. Local parity, PR CI and a merge GO are not qualification. RAV is mechanical A plus archive evidence and the Lead's semantic B under §§2.5.1–2.5.3, with no reviewer registry, extra certificate or repeated identical review; use the existing maintained tooling. Source-only delivery applies only under Composer §26.1 and CI §2.5, with a package-specific ACTIVE, indexed, Owner-approved Decision that exists before RAV starts, immutable evidence, and re-evaluation of any superseding applicable policy before authorization; invent no Decision during verification. Apply PHP Runtime Security §4 and CI §7.1 at their actual boundaries: the exact current approved snapshot, technical PHP eligibility kept separate, no automatic narrowing and no per-task refresh. A change to the intended release content reopens qualification on the new SHA; a later main outside the target does not by itself invalidate an earlier one. On FAIL, UNRESOLVED or missing evidence stop, and borrow no CI exception from an earlier integration. An independent, explicit Owner Release Authorization for the exact target and SHA must follow qualification and any required Lead acceptance; this Skill grants none of them.
4. **Publish, then verify.** Only after that authorization, apply Library Presentation §§14 and 20.1: Tag and Release on the exact qualified SHA, then external verification from the approved Composer source for the exact package and version. A tag, a release or a cache proves no Publication, and Published is not declared without external resolution and install evidence. Run PAV under CI §2.6 afterwards in a clean isolated external Composer root, home and cache, with the actually observed install mode proven from Composer's installed metadata. When dist is exposed, it is mandatory and a source fallback is not a pass; determine the expected qualified representation from the approved channel and the retained qualification evidence before installation, never after seeing the installed content or by choosing the archive that matches. Compare the exact hashes, refs, required files and retained RAV evidence against it. Where no dist exists, source-only needs the same declaration fixed before RAV, with provenance, current-index and supersession integrity as the contract owns, no late decision and no inference from flags; compare tree blobs under §2.6 and require no archive reference. PAV re-runs no semantic RAV and requalifies nothing.
5. **Reconcile and fail.** Keep Publication State apart from PAV integrity and from live or default-branch freshness under Library Presentation §§8.1.1, 14 and 20.1 and CI §§2.6–2.7. A PAV FAIL with proven exact external availability does not erase Published; contradictory availability calls the canonical RE-VERIFY. On NOT PASS record the cause and route it under CI §2.6: with the qualified content intact, correct a channel, metadata, cache or mirror fault in the channel and repeat PAV without a new release; a defect in the published immutable content needs a new exact version under §2.7; an unknown cause remains NOT PASS. Update a stale static live claim when needed, independently of PAV, and make no formal synchronization when the claim did not change. Never move or retag a tag, replace a published artifact, or present an edit to main as a repair of the immutable artifact; authorized live-state documentation reconciliation remains allowed. Record the outcome, the exact refs and the references in the existing work record, and stop the affected part when authority or evidence is missing. Add no duplicate release checklist and no new requirement.

- Invoke `maatify-engineering-execution` when executing an authorized step in this scope.
- Invoke `maatify-lead-engineering-review` when the Lead plans or reviews work in this scope.
- Invoke `maatify-strict-release-acceptance` when the Lead accepts an exact RC or Stable target.
- Invoke `maatify-impact-analysis` when the release reaches consumers, other artifacts or a shared contract.
- Invoke `maatify-contract-verification` when a public interface or consumer guarantee is affected.
- Invoke `maatify-testing-verification` when changed behavior or a gate needs executable evidence.
- Invoke `maatify-documentation-verification` when a release-facing doc, claim or example changes.
- Invoke `maatify-package-development` when the work still builds the library rather than releasing it.
- Invoke `maatify-standards-adoption-upgrade` when an actual Adoption, Upgrade or Manifest Validation is authorized.

When a condition applies, open its referenced clause or Skill. Stop the affected step and report the gap to the Lead if an applicable input cannot be resolved.

## Canonical references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#7.1`

## Conditional references

- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.1.2`
- `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md#13.1.3`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#10.1`
- `standards/STANDARDS_ADOPTION_STANDARD_AR.md#16`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#3`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#6`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#8.1.1`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14.1`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14.1.1`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14.1.2`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14.1.3`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14.1.4`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#14.6`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#15`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#20.1`
- `standards/packages/LIBRARY_PRESENTATION_STANDARD.md#20.2`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#12`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#17`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#24`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#26`
- `standards/packages/COMPOSER_PACKAGE_STANDARD.md#26.1`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#8`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#9`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#10`
- `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#11`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.4`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.5`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.5.1`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.5.2`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.5.3`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.6`
- `standards/packages/CI_WORKFLOW_STANDARD.md#2.7`
- `standards/packages/CI_WORKFLOW_STANDARD.md#7.1`
- `standards/php/PHP_RUNTIME_SECURITY_STANDARD.md#4`

## Required Skills

- `maatify-standards-context-lifecycle`

## Conditional Skills

- `maatify-engineering-execution`
- `maatify-lead-engineering-review`
- `maatify-strict-release-acceptance`
- `maatify-impact-analysis`
- `maatify-contract-verification`
- `maatify-testing-verification`
- `maatify-documentation-verification`
- `maatify-package-development`
- `maatify-standards-adoption-upgrade`
