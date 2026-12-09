# Policy layer guide

## Purpose

Own authorization decisions and row-level scopes for core resources through CakePHP Authorization policies.

## Ownership

- Policies extend `App\Policy\BasePolicy`.
- Entity and table policies own `can*` methods and scope methods for their resources.
- Controllers invoke policies; policies do not render UI or perform persistence side effects.

## Local Contracts

- Use `canAdd`, `canEdit`, `canDelete`, `canView`, `canIndex`, and `canGridData` naming.
- `canGridData()` should usually delegate to `canIndex()`.
- Put branch filtering in `scopeIndex()` and table `addBranchScopeQuery()` implementations.
- Let `BasePolicy::before()` handle super-user bypass.
- Model-level actions that a controller authorizes with `authorizeModel()` belong on the table policy only.
  Navigation checks (`Member::canAccessUrl`) fall back to the table policy when the entity policy lacks the method.
- Preserve flexible signatures on base and overridable policy methods.
- Return explicit authorization failures consistently with nearby policy code.
- Record visibility does not imply PII visibility. Apply `viewPii` per member to serializers, contact lookups and exports; private-field searches require the matching scope.
- Attendance enrichment uses `GatheringAttendancePolicy::canViewShared` so audience consent and recipient branch scope are checked together.
- Gathering activity assignment supplements native rules through `GatheringActivityDelegationRegistry`.
  Providers use `canAssignNatively` to prevent inherited grants from passing onward; never merge
  event grants into global identities or general gathering-edit permissions.
  `GatheringPolicy::canViewManagement` preserves native gathering view/edit and steward access.
  Activity-only access may show preparation tools, but cannot expose private staff or record details.

- Approval details and candidate discovery require entity authorization. Current pending eligibility and prior responses have distinct read permissions; service-principal identifiers are not member identifiers. See `app/docs/security-review-boundaries.md`.

## Work Guidance

1. Review `BasePolicy` and a neighboring policy before adding or changing permissions.
2. Keep authorization decisions deterministic and based on identity, permissions, entity state, and branch scope.
3. Add targeted tests for new policy branches and denied cases, not just allowed paths.
4. When a policy affects grids or index pages, verify the controller applies the matching scope.

## Verification

- Policy tests: `vendor/bin/phpunit tests/TestCase/Policy/...`
- Core unit suite: `vendor/bin/phpunit --testsuite core-unit`
- Changed PHP files: `vendor/bin/phpcs path/to/policy.php`

## Child AGENTS index

No child `AGENTS.md` files are currently present.
