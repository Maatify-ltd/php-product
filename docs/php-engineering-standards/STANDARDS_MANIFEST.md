# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `00b71f00231aaaca820703f40e429093cfebee2c`
- **Adoption Date:** `2026-12-23` (first recorded on `2026-10-12`)
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below match the exact Adoption Commit byte for byte.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.1.0`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `7.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `7.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

## Resolved Applicable Standards Set

| Standard ID | Version | Local path | Resolution provenance |
|---|---:|---|---|
| `std-package-building` | `7.3.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /`. Standalone reusable Composer library with package-owned PDO/MySQL persistence. |
| `std-composer-package` | `11.1.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /`. The repository root is the standalone package root. |
| `std-ci-workflow` | `10.3.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /`. Package-owned CI. |
| `std-library-presentation` | `7.1.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /`. Standalone library presentation and distribution. |
| `std-testing` | `5.2.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /`. Package-owned verification, including MySQL integration. |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | `composer-package @ /`. Manually maintained PHP source. |
| `std-php-coding-style` | `1.1.0` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | `composer-package @ /`. Manually maintained PHP code. |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | Both activations. Durable documentation and governance records. |
| `std-public-contract-evolution` | `1.2.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | Both activations. The published `1.0.0-rc.1` exposes a supported public contract. |
| `std-decision-governance` | `1.1.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | `repository-governance @ /`. Repository decision governance. |
| `std-ai-collaboration-workflow` | `14.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | `repository-governance @ /`. Repository engineering collaboration. |
| `std-github-phase-stack-workflow` | `5.1.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | `repository-governance @ /`. GitHub phase and integration governance. |

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
|---|---|---|---|
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `128884b90d195a1e593d1bea92e78f5686e99af55fea0bd4b89dce5731187697` |
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `3d6d2fa486bd1a568e219472d66a3cdfa527d38c23731a51cf5177be115a582c` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `5c14a650bf7babb708faee1206c0f1a57e60f10cefb1b62a370183a0ec6708e7` |

## Resolution Summary

**Stage 1.** `composer-package @ /` contributes ten direct candidates and `repository-governance @ /` contributes five. Neither Profile extends another. Documentation Lifecycle and Public Contract Evolution are shared, which leaves thirteen distinct candidates, and every candidate path exists at the Adoption Commit.

**Stage 2.** Twelve candidates apply. The root is the standalone `maatify/php-product` library with its own Composer manifest, PHP source, package-owned MySQL persistence, CI, and repository governance. `std-external-provider-verification` is excluded by its own §1 because the repository owns no provider-specific contract. Public Contract Evolution applies because `1.0.0-rc.1` is published. PHP Runtime Security is not a candidate: `composer-package` `7.0.0` does not require it, and the repository owns no Deployable Project Host runtime.

**Reference closure.** Relative file links in the pinned Standards resolve inside the final pinned sets, except the Composer Package Profile's structural reference to the excluded External Provider Verification candidate. There are no mixed pins.

**Profile versions.** The completed `VALID` [Persistence adoption](https://github.com/Maatify-ltd/php-persistence/pull/150) freezes `repository-governance` `4.0.0` (blob `4ec0c4513b9c49480996bc9e6e0bb48d9639f4ed`), which is pinned here unchanged, and `composer-package` `6.0.0` (blob `a27f022377be1af43bd531bd69fca588546744b7`). The pinned `composer-package` `7.0.0` (blob `2f578b162ec6b02e44dce1a3d3d217b81e93b479`) is the Major version calculated from that baseline after the PHP Runtime Security requirement was removed. No version is reused for different content.

**Scope of the result.** `VALID` describes the resolution and the pinned files. Package compliance and release acceptance are verified separately. The previous pin was `1f560795397f24bddcc3d09b982ff93a77f7154e`; its record and the earlier upgrade records are in the [previous Manifest](https://github.com/Maatify-ltd/php-product/blob/fd507263ae300dff04207de333e5ddf6be687afb/docs/php-engineering-standards/STANDARDS_MANIFEST.md).
