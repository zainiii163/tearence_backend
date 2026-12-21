# Platform activity & analytics

Unified Super Admin analytics and customer troubleshooting on top of the
existing WWA records.

## Components

| Layer | File |
|---|---|
| Ledger table | `database/migrations/2026_12_20_000002_create_platform_activity_events_table.php` |
| Model | `app/Models/PlatformActivityEvent.php` |
| Writer (best effort) | `app/Services/Platform/PlatformActivityLogger.php` |
| Request logging | `app/Http/Middleware/RecordPlatformActivity.php` |
| Correlation id | `app/Http/Middleware/AssignCorrelationId.php` |
| Canonical identity | `app/Support/AdminIdentity.php`, `app/Http/Middleware/AuthenticateAnyGuard.php` |
| Capability + audit | `app/Services/Platform/AdminAccessService.php` |
| Platform metrics | `app/Services/Platform/PlatformAnalyticsService.php` |
| APIs | `app/Http/Controllers/Admin/{PlatformAnalyticsController,CustomerTroubleshootingController}.php` |
| Retention | `app/Console/Commands/PrunePlatformActivity.php` |

## Authorization

- `jwt.any` authenticates a JWT on the `admin` (users) or `api` (customer)
  guard. Provider binding depends on the JWT library configuration and claims;
  the legacy-route test is not a proof for every token shape.
- `AdminMiddleware` then uses `AdminIdentity::resolve()` (same two guards).
- Platform analytics: `is_super_admin`, `can_view_analytics` or
  `can_manage_dashboard`.
- Customer activity: `is_super_admin`, or a `users`-table administrator with
  `can_view_security_logs`. Customer roles/flags other than `is_super_admin`
  are not accepted, and there are no email/`customer_id = 1` exceptions.
- Every access attempt, granted or denied, is written as an `admin_access`
  event with the endpoint, capability, actor and (for searches) a query hash.

## Recorded activity

- Signups, successful/failed logins, 2FA and verification attempts, password
  reset attempts, posting/account mutations (from the API middleware).
- Identity: actor type/id and email when known; platform/source; approximate
  city/country; device/browser category; HTTP method/status; correlation id;
  safe error code/summary.
- The ledger has no raw IP/UA/coordinate columns. Metadata keys are redacted by
  `SensitiveDataFilter`; strings are truncated. Response error summaries are
  copied and truncated rather than fully scrubbed: sensitive-content exclusion
  is a release-review gap, not an unconditional guarantee.
- IP location is resolved through the existing `stevebauman/location` package,
  cached by hashed IP for one hour, and only city/country are stored. Local and
  private addresses skip lookup. There is no GPS tracking.

## Metrics

`PlatformAnalyticsService` declares each metric with its source table(s):
registrations, active users, pageviews, sessions, advert views/clicks/
impressions/shares, posts (10 listing tables with a per-category series),
searches (first-page submitted result searches only; a SHA-256 query hash and
length are stored, never text), job applications, enquiries, bookings, purchases/
orders and payment-table rows split into successful/pending/failed/refunded plus
unclassified. Active users are range-wide distinct customer `(actor_type,
actor_id)`, excluding administrative identities and actions. Advert impressions
are deduplicated per viewer/listing/day and cover listing adverts only; other
advert categories use separate counters.
`platform = app` applies to traffic metrics and activity attribution; table
metrics without reliable attribution return `supported: false` rather than
invented app data. Platform labels are client-declared. The mobile contract is
`docs/mobile-analytics-contract.md`.

## Legacy login_logs review (W7.4)

- `login_logs` (pre-existing) stores raw IP address, full user agent,
  latitude/longitude and free-form `meta`, with no automated retention.
- Preserved for security alerting and admin audit; **no records were deleted**
  and the existing indexes and `is_admin_backend`/`successful` flags remain.
- The new troubleshooting API never returns those raw fields: it maps only
  country/city, status, failure reason and timestamps.
- Approval proposal and implementation gates: [login-log-privacy-retention.md](login-log-privacy-retention.md).
  No legacy prune command or approved retention window exists yet.

## Performance and deployment

- Ordinary public GET navigation is not logged by the activity middleware;
  matching search GETs and mutations are. Traffic tracking is a separate endpoint.
- One indexed insert per mutation, wrapped in `try/catch`; a logging failure
  never reaches the request. Geo lookup is cached and skipped for local IPs.
- The ledger lives in the database, so multiple app servers behind an AWS load
  balancer share it. No local files are used; JWT is stateless and the cache
  uses the configured store. Correlation ids come from the request header or a
  generated UUID and are echoed in `X-Correlation-ID`.
- Indexes cover date/type, actor, email, correlation, platform and status.

## Retention and operations

- Default retention: **180 days** (`PLATFORM_ACTIVITY_RETENTION_DAYS`).
- `php artisan platform:prune-activity [--days=N]`, scheduled daily at 02:20.
- Traffic analytics keeps its separate **90-day** window.

## Endpoints

```
GET /api/v1/admin/platform/analytics
GET /api/v1/admin/platform/analytics/activity
GET /api/v1/admin/platform/customers/search?q=
GET /api/v1/admin/platform/customers/{customerId}/timeline
```

All require `jwt.any` + `admin`, are throttled `60,1`, and return
`Cache-Control: no-store, private`.

## W7.5 handover

- [Release runbook and known acceptance gaps](analytics-release-w75.md)
- [Scoped commit plan / pending Session 1 confirmation](analytics-commit-plan-w75.md)
- [Super Admin walkthrough](analytics-super-admin-walkthrough.md)
- `TRUSTED_PROXIES` now requires explicit environment-specific IPs/CIDRs; blank
  trusts none. AWS architecture and source ranges remain unconfirmed.
