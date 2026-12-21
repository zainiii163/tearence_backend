# W7.5 analytics release preparation

Date: 2026-12-21. **Prepared; not approved to deploy or commit.**
W7.6 dispositions of the gaps below are recorded in
[analytics-corrections-w76.md](analytics-corrections-w76.md); remaining
limitations there still apply.
User confirmed AWS architecture is unconfirmed and Session 1 confirmation is pending.
Analytics behavior is frozen; W7.5 changes are proxy configuration, focused tests
and handover documentation. No migration, deployment, push or merge was performed.

## Release gates and evidence

| Item | Status / action |
|---|---|
| Shared-file integration | Pending Session 1; use [commit plan](analytics-commit-plan-w75.md) |
| AWS ingress | Pending infrastructure owner: full hop chain, source CIDRs, origin restrictions |
| Proxy implementation | Wildcard removed; config-backed explicit IP/CIDR allowlist; blank trusts none |
| Focused W7.5 verification | `php artisan test --filter=TrustedProxyConfigurationTest`: 5 passed, 14 assertions; no DB fixtures used |
| W7.4 evidence | Prior production build, HTTP permissions, search/timeline and tests retained as historical evidence; not rerun |
| Remaining browser evidence | Real 60-second refresh and mobile viewport acceptance remain unverified; timer tests do not prove layout |
| Mobile | Contract/checklist ready; Maaz's device integration and attribution pending |
| Legacy log retention | Recommendation only; approval and implementation pending |

### Corrections to the W7.4 acceptance summary

These are known gaps from the reviewed diff, not a new feature audit:

- Suggestions and administrative search requests count as searches; submitted-search
  accuracy is not accepted. The services search QA request returned 500.
- View/click fixtures prove aggregation, not advert endpoint ingestion or impressions.
- Booking/enquiry/application/purchase/payment table comparisons do not prove
  successful end-to-end creation. The posting test asserted a log/status, not a
  successful business creation.
- Active-user totals sum daily distinct IDs (without actor type); payment counts
  include source rows without universal successful-status filtering.
- The frontend category options come from post categories while the summary API
  validates metric categories; not every dropdown value is contract-compatible.
  Full browser category-filter acceptance is therefore still pending.
- Login mirroring can duplicate entries in the combined timeline. Each source is
  capped at 1,000 rows before filtering/pagination; it is not a complete export.
- Error summaries are truncated, not comprehensively scrubbed. Release review is
  required before claiming sensitive data can never appear in free-text fields.
- Legacy-route rejection does not establish provider binding for every JWT shape.
- Prior ~8 ms incremental logger timing is local/noisy, not an agreed performance
  SLO. Summary requests took several seconds; no staging latency acceptance exists.
- QA accounts were deleted during W7.4 despite the earlier retain-until-acceptance
  requirement. Do not rely on the old fixture IDs; replacement fixtures need an
  agreed staging/QA owner and lifecycle.
- Identical migration diff statistics did not establish byte-for-byte preservation.

Release owner must explicitly disposition these gaps; this document is not blanket
acceptance. No analytics rewrite is included in W7.5.

## Deployment prerequisites

1. Approve the scoped backend/frontend commits and record both SHAs/artifact IDs.
   Build only that approved tree, not the current mixed dashboard workspace.
2. Confirm staging hostname, DB connection, runtime/PHP extensions and locked
   dependencies. Preserve `APP_KEY` and JWT settings; do not regenerate keys.
3. Verify backups and restore access. Inspect existing `customer`, `users`,
   `login_logs`, permission columns and metric source tables. Missing metric sources
   must remain visibly unavailable, not be silently interpreted as zero.
4. Configure `APP_URL`/HTTPS, CORS for the approved frontend, cache and scheduler.
   Use a shared cache/rate-limit store across app nodes and an environment-specific
   cache namespace. Summary cache lifetime is 45 seconds.
5. Approve `TRAFFIC_RETENTION_DAYS=90`, `PLATFORM_ACTIVITY_RETENTION_DAYS=180`
   (current defaults) and `PLATFORM_ACTIVITY_GEO_CACHE=3600`. Confirm geolocation
   provider/network access and its privacy implications.
6. Run the scheduler on one designated node. Existing jobs use `withoutOverlapping`,
   not `onOneServer`; do not assume this guarantees a single run on multiple hosts.
   New jobs delete records at 02:10 and 02:20 in the application timezone.
7. Build frontend against approved staging `/api/v1` origin via
   `REACT_APP_API_BASE_URL`; configure SPA route fallback. Never reuse the local
   QA proxy as a staging server.

## Environment-specific trusted proxies

`config/trustedproxy.php` reads comma-separated `TRUSTED_PROXIES`. Configuration
cache is supported. Wildcards, hostnames, malformed CIDRs and `/0` ranges are
rejected; invalid configuration fails requests. Empty configuration ignores all
forwarded headers and may cause wrong HTTPS/IP behavior behind a load balancer.

Local direct access:
```dotenv
TRUSTED_PROXIES=
```

Staging and production: supply separate approved source IP/CIDR lists through
environment configuration. **No real AWS ranges are known or prescribed here.**
The header set supports AWS ALB `X-Forwarded-For`, port and proto; forwarded host
is not trusted.

Infrastructure confirmation checklist:
- Document client → CloudFront (if any) → ALB → Nginx (if any) → PHP.
- Confirm which address PHP sees as `REMOTE_ADDR` and how each hop appends,
  replaces or preserves forwarded headers. Include only necessary trusted hops.
- For ALB, approve actual load-balancer subnet CIDRs and restrict target ingress
  to the ALB security group. Do not broadly trust the whole VPC by default.
- If CloudFront exists, approve its origin-facing ranges/update procedure and
  restrict ALB origin access accordingly. Verify header normalization at each hop.
- Confirm origin cannot be reached directly by arbitrary clients. Confirm any
  web-server real-IP rewriting; a PHP allowlist alone does not secure that layer.
- Stage with the approved list; verify effective client IP, HTTPS, port and host,
  plus untrusted direct requests ignoring forged forwarded headers.
- Record the approved values/owner outside public handover docs. Rebuild config
  cache and restart long-lived workers after changes.

## Staging migration procedure (instructions only)

Run from the approved backend release, with its environment already bound to the
approved **staging** database. Verify host and database name privately first.
Do not run a blanket migration over the 71 unrelated edited migrations.

1. Take a staging snapshot; run `php artisan migrate:status`.
2. Inspect both target tables. Each `up()` skips an existing table, so a successful
   migration is not proof of schema correctness. Reconcile any pre-existing table
   with its migration definition before proceeding.
3. Preview only the two new migrations:
```bash
php artisan migrate --pretend --path=database/migrations/2026_12_20_000001_create_traffic_events_table.php
php artisan migrate --pretend --path=database/migrations/2026_12_20_000002_create_platform_activity_events_table.php
```
4. After staging change approval, apply in the same order:
```bash
php artisan migrate --force --path=database/migrations/2026_12_20_000001_create_traffic_events_table.php
php artisan migrate --force --path=database/migrations/2026_12_20_000002_create_platform_activity_events_table.php
php artisan migrate:status
php artisan config:cache
```
5. Record migration batch IDs; verify unique event IDs and time/actor indexes.
   Activate backend before frontend; restart PHP/queue long-lived processes with
   the normal release procedure (the ledger writer caches table availability).
6. Perform a small staging smoke: authorized/denied reporting, one public tracked
   pageview and duplicate retry, customer search/timeline, forwarded-header checks.
   Observe `generated_at`, API status and correlation IDs without copying secrets.
   Complete only outstanding refresh/mobile browser checks; do not repeat the audit.
7. Enable approved scheduler jobs after retention settings are confirmed.

## Rollback

- Trigger rollback for new authorization errors, broken HTTPS redirects/client IPs,
  missing events, schema incompatibility or agreed latency/error-rate regression.
- Restore the previous approved frontend and backend artifacts/configuration using
  the normal release switch. Restart long-lived processes and rebuild config cache.
  Roll back only this release's scheduled jobs; preserve unrelated scheduled work.
- Prefer leaving both additive tables intact. Preserve the ledger and migration
  history for investigation. The mutation flag disables middleware mutation/search
  recording only; it is **not** a complete kill switch for login/audit/traffic.
- For a proxy incident, restore a previously approved explicit list; never use `*`
  as an emergency fix. If no approved list exists, stop promotion and correct ingress.
- Both migration `down()` methods drop their tables. Do not run blanket
  `migrate:rollback`, `migrate:fresh` or `migrate:reset`. Schema rollback requires
  separate approval, a snapshot, stopped writers and confirmed batch contents.
  A DBA should execute only the approved two downs in reverse order after verifying
  the installed Laravel rollback semantics and whether a table predated this release.
- Deletions from retention jobs require backup recovery; code rollback cannot undo
  them. Do not prune legacy login logs as part of deployment or rollback.

## Handover

- Maaz: [API contract and checklist](mobile-analytics-contract.md).
- Clive, Rizky, Vikas, Shihab: [workspace walkthrough](analytics-super-admin-walkthrough.md).
- Privacy/security owner: [retention approval proposal](login-log-privacy-retention.md).
- Session 1/release owner: [shared-file and commit checklist](analytics-commit-plan-w75.md).
