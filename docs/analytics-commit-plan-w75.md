# Analytics commit plan / Session 1 integration gate

**Prepared, not staged or committed.** User confirmed Session 1 sign-off is pending.
No commit hashes can be supplied until integration is verified.

**W7.7 update:** the analytics candidate now also contains
`app/Support/ActivityPrivacy.php`, `app/Support/AnalyticsAttribution.php`,
`app/Support/BoundJwtIdentity.php`, `app/Services/Platform/CustomerTimelineService.php`,
`database/migrations/2026_12_21_000001_add_analytics_attribution.php`,
`database/migrations/2026_12_21_000002_add_impression_event_to_listing_analytics.php`,
`tests/Feature/AnalyticsCorrectionsTest.php`, `tests/Feature/W76BusinessWorkflowTest.php`
and `docs/analytics-corrections-w76.md`, `docs/analytics-w77-handover.md`, plus
modified `AnalyticsController.php`, `SearchController.php` and `VehicleController.php`.
`docs/dashboard-handoff-w84.md` is Session 1's file and must not be included.
Shared-file ownership confirmation is still pending.

Reviewed baselines (2026-12-21):
- Backend HEAD: `7b7c80305153ac2442989663411f8753fd6ca0d7`
- Frontend HEAD: `7ee10cf96309ad10b079b9cb496e5f6182a63f7c`

Recheck HEAD and the selected hunks after Session 1 responds; the workspaces are
shared and remain mutable. Do not use `git add .`, `git add -A`, directory-wide
migration staging, or stash/reset another session's changes.

## Proposed commits

### Backend A — `feat(analytics): add traffic and platform reporting with audited access`

Dedicated new files (explicit path allowlist):
```text
app/Console/Commands/PrunePlatformActivity.php
app/Console/Commands/PruneTrafficEvents.php
app/Http/Controllers/Admin/CustomerTroubleshootingController.php
app/Http/Controllers/Admin/PlatformAnalyticsController.php
app/Http/Controllers/Admin/TrafficAnalyticsController.php
app/Http/Controllers/TrafficController.php
app/Http/Middleware/AssignCorrelationId.php
app/Http/Middleware/AuthenticateAnyGuard.php
app/Http/Middleware/RecordPlatformActivity.php
app/Http/Requests/TrackTrafficRequest.php
app/Models/PlatformActivityEvent.php
app/Models/TrafficEvent.php
app/Services/Platform/AdminAccessService.php
app/Services/Platform/CustomerTimelineService.php
app/Services/Platform/PlatformActivityLogger.php
app/Services/Platform/PlatformAnalyticsService.php
app/Services/Traffic/TrafficAnalyticsService.php
app/Services/Traffic/TrafficTracker.php
app/Support/ActivityPrivacy.php
app/Support/AnalyticsAttribution.php
app/Support/AdminIdentity.php
app/Support/BoundJwtIdentity.php
app/Support/RequestFingerprint.php
app/Support/SensitiveDataFilter.php
config/platform_activity.php
config/traffic.php
database/migrations/2026_12_20_000001_create_traffic_events_table.php
database/migrations/2026_12_20_000002_create_platform_activity_events_table.php
database/migrations/2026_12_21_000001_add_analytics_attribution.php
tests/Feature/CustomerTroubleshootingTest.php
tests/Feature/PlatformActivityTest.php
tests/Feature/PlatformAdminAccessTest.php
tests/Feature/PlatformAnalyticsMetricsTest.php
tests/Feature/TrafficAnalyticsTest.php
```

Shared hunks below must be approved and included with this commit so middleware,
models, routes and audit dependencies land together. Do not commit only the new
files as a purported complete feature.

### Backend B — `fix(proxy): require environment-specific trusted proxy ranges`

```text
app/Http/Middleware/TrustProxies.php
config/trustedproxy.php
tests/Feature/TrustedProxyConfigurationTest.php
```

Deployment depends on confirmed ingress values. Focused verification: 5 tests,
14 assertions passed against the application middleware; no DB workflow repeated.

### Backend C — `docs(analytics): add release runbook and team handover`

```text
docs/traffic-analytics.md
docs/platform-analytics.md
docs/mobile-analytics-contract.md
docs/analytics-release-w75.md
docs/analytics-commit-plan-w75.md
docs/login-log-privacy-retention.md
docs/analytics-super-admin-walkthrough.md
```

### Frontend A — `feat(analytics): add traffic and Super Admin analytics workspaces`

Dedicated new files:
```text
src/Component/Analytics/CustomerTroubleshootingPanel.jsx
src/Component/Analytics/CustomerTroubleshootingPanel.test.jsx
src/Component/Analytics/PlatformAnalyticsPanel.jsx
src/Component/Analytics/PlatformAnalyticsPanel.test.jsx
src/Component/Analytics/TrafficAnalyticsPanel.jsx
src/Component/Analytics/TrafficAnalyticsPanel.test.jsx
src/Component/Analytics/TrafficTracker.jsx
src/Component/Analytics/TrafficTracker.test.jsx
src/Component/Analytics/trafficRanges.js
src/Component/Analytics/trafficRanges.test.js
src/Pages/AdminCustomerTroubleshootingPage.jsx
src/Pages/AdminPlatformAnalyticsPage.jsx
src/Pages/AdminTrafficAnalyticsPage.jsx
src/services/PlatformAdminService.js
src/services/TrafficAnalyticsService.js
src/utils/trafficSession.js
```

Include approved `src/App.jsx` wiring and `src/Pages/SuperAdminDashboard.jsx`
navigation hunks in the same commit. The 60-second service timeout is part of
`PlatformAdminService.js`. No dependency or build-script changes are required.

## Session 1 confirmation packet

All confirmations below are **pending**, not implied by the diff review.

| Shared file | Proposed analytics scope | Session 1 confirmation needed |
|---|---|---|
| Backend `app/Console/Kernel.php` | Two retention schedules only | Scheduler ownership and approved deletion windows |
| Backend `app/Http/Kernel.php` | Correlation/activity middleware; `jwt.any` alias | Middleware ordering and shared auth compatibility |
| Backend `app/Services/LoginAuditService.php` | Logger import and best-effort mirror | Preserve security alerts; approve integration |
| Backend `app/Http/Controllers/AnalyticsController.php` | Correct authenticated customer resolution for advert click tracking | Preserve existing analytics endpoint behavior |
| Backend `app/Http/Middleware/AdminMiddleware.php` | Canonical identity resolution | Legacy-route behavior and ownership |
| Backend `app/Models/User.php` | Revised `isAdmin()` permission rules | Shared auth change; approve explicitly |
| Backend `app/Http/Controllers/AuthController.php` | `loginAdmin()` privilege check only | Keep business category/`Rule` validation in Session 1 scope |
| Backend `routes/api.php` | Traffic and platform route blocks only | Exclude KYC route-group change; retain it in working tree |
| Backend `tests/Feature/AdminAuthenticationTest.php` | Candidate companion auth test | Confirm owner before inclusion with auth hunks |
| Backend `app/Http/Middleware/TrustProxies.php` | W7.5 allowlist configuration | Confirm no conflicting middleware edits |
| Frontend `src/App.jsx` | Tracker import/mount, three lazy imports/routes | `hasAdminPermission` / ProtectedRoute changes need separate ownership decision |
| Frontend `src/Pages/SuperAdminDashboard.jsx` | Analytics links, navigation hook and overflow classes | Confirm these don't absorb dashboard work |

Ask Session 1 to provide: reviewed HEADs; per-file/hunk acceptance; dependencies
that must land first; conflict resolution; final owner and timestamp. Do not assume
global route-access changes belong to analytics just because they share a file.
The frontend auth gate affects all admin routes; if it remains in Session 1's
commit, record that dependency and validate the selected analytics tree.

## Explicit exclusions

- All 71 pre-existing modified migration files; only the two December 20 analytics
  migrations and the single December 21 attribution migration above belong to
  this candidate.
- Concurrent business/dashboard/KYC/jobs/store/reviews/funding changes, including
  `BusinessController.php`, `StaffManagementController.php`, API job/image
  controllers, `BusinessTeamRolesTest.php`, and `config/cors.php`.
- Frontend `package.json`, `scripts/build-safe.cjs`, `src/index.js` import reorder,
  `UserDashboard.jsx`, dashboard component work and other non-allowlisted files.
- Local logs, temporary PHP scripts, generated builds, QA credentials and fixtures.

## After confirmation (not executed)

1. Record Session 1's agreement in this document. Coordinate exclusive staging/
   commit access to each repository's shared index for this short step.
2. Add dedicated files by exact path; use interactive hunk staging for shared
   files. Split mixed hunks rather than staging whole auth/routes/App files.
3. Inspect `git diff --cached --name-status`, `git diff --cached` and
   `git diff --cached --check`. Confirm only the two approved migrations appear.
   Check for secrets and unrelated hunks, not just a matching file count.
4. Verify the candidate from an isolated copy of the staged tree so unstaged
   Session 1 changes cannot hide a dependency. Run only checks affected by the
   final integration; use approved isolated QA configuration for DB tests.
5. Create the scoped commits above; record their SHAs and dependencies in the
   release runbook. Confirm excluded working-tree/index content was preserved.
6. Stop before push/merge/deployment; obtain the corresponding approval.
