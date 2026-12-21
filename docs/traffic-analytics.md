# First-party traffic analytics

Server-side pipeline for real website traffic, built to be reused across WWA
websites. The Super Admin dashboard reads only `traffic_events`; no figure is
simulated.

## Privacy

- **No raw IP address or user agent is stored.** The visitor identifier is
  `HMAC-SHA256(APP_KEY, ip | user-agent | UTC date)`, rotated daily to limit
  long-term linkability.
- The session id is a random value kept by the browser in `sessionStorage`
  (no cookie, no localStorage, no fingerprinting); the frontend tracker honours
  `navigator.doNotTrack`.
- Only the path is stored: query strings are stripped and email-looking
  segments are replaced with `[email]`.
- Referrers are reduced to the external host name; internal navigation is
  stored as `direct`.
- `unique_visitors` is an **estimate** (`COUNT(DISTINCT visitor_hash)`);
  daily rotation can over-count a returning visitor across days.

## Retention

- Default 90 days (`config/traffic.php`, `TRAFFIC_RETENTION_DAYS`).
- `php artisan traffic:prune [--days=N]` deletes older events.
- Scheduled daily at 02:10 in `app/Console/Kernel.php`.

## Public collection

`POST /api/v1/traffic/track` — throttled `60,1`, JSON:

```json
{ "event_id": "00000000-0000-4000-8000-000000000001", "session_id": "example-session-01", "path": "/jobs/123", "referrer": "https://example.com/page" }
```

- `event_id` is unique: retries and double-fired SPA route changes are ignored.
- Bots (User-Agent patterns), excluded paths (`/admin`, `/dashboard`, auth
  pages, ...) and empty user agents are dropped.
- Valid requests return `202 {"status":"accepted"}`, including dropped/duplicate
  events. Invalid payloads return 422; throttled requests return 429.

## Super Admin reporting

`GET /api/v1/admin/traffic/summary` and `GET /api/v1/admin/traffic/pages`
(`jwt.any`), with `range=today|7d|30d|custom` and `from`/`to` (`Y-m-d`,
maximum 366 days).

Routes use the canonical `jwt.any` + `admin` middleware, and
`TrafficAnalyticsController` adds an explicit check: the authenticated User
**or** Customer must have `is_super_admin = true`. An `admin` role, a
`customer_id = 1`, or a hard-coded email alone returns 403; guests get 401.
Customer flags can never bypass the canonical admin middleware.

Response metrics: `pageviews`, `visits` (= one per session), `sessions`,
`unique_visitors`, `pages_per_visit`, a zero-filled daily `trend`, top pages,
categories, referrers, devices and browsers.

## Reuse on another WWA website

Backend (Laravel):

1. Copy the migration, `TrafficEvent`, both `Traffic` services, the request,
   both controllers, `PruneTrafficEvents` and `config/traffic.php`.
2. Run the additive migration, then add the two route blocks
   (`/traffic/track` with `throttle:60,1`; `/admin/traffic/*` with
   `jwt.any` + `admin`). Include `AuthenticateAnyGuard` and `AdminIdentity`
   with the reviewed middleware integration.
3. Adjust `config/traffic.php`: `categories` and `excluded_prefixes` are
   site-specific; keep the bot patterns and retention window.
4. Keep the explicit `is_super_admin` check in the reporting controller.
5. Schedule `traffic:prune` daily.

Frontend (React):

6. Mount `TrafficTracker` once inside the router; it needs no props.
7. Point `TrafficAnalyticsService` at the site API and render
   `TrafficAnalyticsPanel` in the Super Admin area (the WWA route is
   `/admin/traffic`).
8. Add the navigation entry only for super admins.

Required environment: `APP_KEY` (visitor HMAC) and an approved explicit
`TRUSTED_PROXIES` list when behind a reverse proxy. Optional:
`TRAFFIC_RETENTION_DAYS`. No paid dependency, cookie or external analytics
service is used.

## Tests

`tests/Feature/TrafficAnalyticsTest.php` covers storage/privacy columns,
de-duplication, bot and admin-path filtering, payload validation, 7/30/custom
date aggregation, 401/403/200 authorization, breakdowns, the pages endpoint,
custom-range validation and retention pruning.
