# Mobile analytics & activity integration contract (v1)

Status: **contract only**. The WWA mobile app has not been connected or tested.
Nothing here claims that `platform = app` data exists yet; the reporting API
explicitly returns `supported: false` for app-only table metrics.

## 1. Authentication

The mobile app uses the same customer identity as the website.

| Step | Request | Notes |
|---|---|---|
| Sign in | `POST /api/v1/auth/login` `{email, password}` | Returns `data.access_token` (JWT, `api` guard / customer provider) |
| Web-style sign in | `POST /api/v1/auth/web-login` | Same token shape |
| Refresh | `POST /api/v1/auth/refresh` with `Authorization: Bearer <token>` | Store the new token |
| Authenticated calls | `Authorization: Bearer <token>` | 401 = re-authenticate |
| Sign up | `POST /api/v1/auth/register` | Server records the signup activity |

Never ship the `admin` guard or `login-admin` in the app. Admin analytics is a
Super Admin web workspace only.

## 2. Event ingestion

`POST /api/v1/traffic/track` (public, `throttle:60,1`).

```json
{
  "event_id": "uuid-v4",
  "session_id": "8-64 chars [A-Za-z0-9_-]",
  "path": "/jobs/123",
  "referrer": "https://example.com/page",
  "title": "Job detail",
  "platform": "app"
}
```
`platform` is optional (`website` default, `app` accepted). For other API calls,
send `X-Analytics-Platform: app` so server-side activity is attributed. Both are
client-declared labels, not device proof or authorization; invalid values are 422.

Rules:

- `event_id` is the idempotency key. Retrying the same event must reuse it.
- `session_id` lives for the app session only; do not persist it across installs.
- Send the pathname only: no query string, email, phone or search text in `path`.
- The server strips query strings, redacts email-like segments, filters bots,
  drops `/admin`, `/dashboard` and auth paths, and stores no raw IP or user agent.
- The server derives a daily-rotating anonymous visitor hash; there is no
  cross-day tracking and no device fingerprint.
- Honour Do Not Track where the platform exposes it (the website does).
- Treat 202 as success. On 429 back off; on 422 do not retry the same payload.
- Tracking must be fire-and-forget: a failure must never block navigation.

### App attribution status

`traffic_events.platform` and activity `platform` attribution are implemented
with backward-compatible `website` defaults. `app_version` and device attestation
are **not** implemented, and the mobile app is not integrated or tested. App
numbers are only as trustworthy as the client-declared label.

## 3. Event schemas

Server-side events are recorded in `platform_activity_events` by the API. The
app should not send these directly; it triggers the corresponding API.

| Event | Trigger | Source | Required fields | Metric |
|---|---|---|---|---|
| `signup` | Successful registration | Server | actor id/email, status 200 | Registrations |
| `login` / `login_failed` | Sign-in result | Server | actor id/email, status | Active users, failed logins |
| `verification_success` / `verification_failed` | Email/phone verification | Server | actor id, status | Verification funnel |
| `posting_activity` | Create/update/delete a listing | Server | actor id, route, status | Posts |
| `account_action` | Profile/password/account change | Server | actor id, route, status | Account actions |
| `admin_access` | Admin reads sensitive data | Server | admin id, endpoint, capability | Audit trail |
| `pageview` | Screen/route opened | App → `/traffic/track` | event/session/path | Pageviews, visits, unique visitors (est.) |
| `search` | Successful first page of `GET /search/services?query=` | Server middleware | no query text; submitted marker | Searches |
| `enquiry` | Contact/enquiry sent | Server table | actor, entity id | Enquiries |
| `booking` | Booking created | Server table | actor, entity id | Bookings |
| `job_application` | Application submitted | Server table | actor, job id | Job applications |
| `purchase` / `payment` | Order/payment completed | Server table | actor, order id, status | Purchases, payments |

## 4. Metric definitions

| Metric | Definition | Caveat |
|---|---|---|
| Pageviews | Count of recorded traffic events | Bots and private paths excluded |
| Visits / sessions | Distinct `session_id` | A visit is one session |
| Unique visitors (est.) | Distinct daily-rotating visitor hash | Returning visitors can be counted once per day |
| Active users | Range-wide distinct customer `(actor_type, actor_id)` | Excludes administrative identities/actions; not a count of all humans using all devices |
| Registrations | New `customer` rows | No app/web split yet |
| Posts | New rows across the listing tables | Category series is per domain |
| Advert views/clicks/impressions | `listing_analytics` event rows | Listing adverts only; impressions are deduplicated per viewer/listing/day. Other advert categories use separate counters and are not aggregated |
| Searches | First-page submitted result searches | Suggestions, autocomplete and admin searches excluded; query text is never stored |
| Enquiries/bookings/applications/purchases/payments | Row counts in the named tables | Payments are split into successful/pending/failed/refunded; unknown real statuses are labelled unclassified. See `PlatformAnalyticsService` |

## 5. Website/app parity checklist

| Capability | Website | Mobile app |
|---|---|---|
| Customer JWT auth | Implemented | Contract only |
| Public page/screen tracking | Implemented (`TrafficTracker`) | Not connected |
| `platform = app` separation | Not implemented | Not implemented |
| Session/visitor privacy model | Implemented | Must match |
| Signup/login/verification events | Implemented server-side | Server-side once the app calls the same APIs |
| Posting/account activity | Implemented server-side | Same APIs |
| Search analytics | Submitted result searches logged | Not integrated; app must use the result endpoint |
| Customer troubleshooting workspace | Implemented (web, Super Admin) | Not applicable |
| Platform analytics workspace | Implemented (web, Super Admin) | Not applicable |
| Admin audit trail | Implemented (web) | Not applicable |

## 6. Exact endpoint examples

### Sign in
```
POST /api/v1/auth/login
Content-Type: application/json

{"email":"member@example.com","password":"********"}
```
```
200 {"status":"Success","message":"Login success","data":{"access_token":"<jwt>","token_type":"bearer","expires_in":3600,"requires_2fa":false}}
401/404 on failure (the attempt is recorded server-side)
```
`expires_in` is configuration-dependent; 3600 is illustrative. Handle 422
validation, 403 restricted account and 429 throttling as well.
If `data.requires_2fa` is true, no usable access token is returned yet:
submit `POST /api/v1/auth/2fa/verify-login` with
`{"pending_token":"<pending-token>","code":"<user-entered-code>"}`.
Keep these values out of diagnostics and analytics.

### Refresh
```
POST /api/v1/auth/refresh
Authorization: Bearer <jwt>
```

### Pageview / screen view
```
POST /api/v1/traffic/track
Content-Type: application/json

{"event_id":"00000000-0000-4000-8000-000000000001","session_id":"qa-session-0001","path":"/jobs/qa","referrer":"https://example.com/page"}
```
```
202 {"status":"accepted"}
422 invalid payload · 429 throttled (back off, reuse event_id only for retries)
```

### Search
Submitted first-page searches are recorded (hash + length only) on these public
result endpoints:

| Endpoint | Query key |
|---|---|
| `GET /api/v1/search/services` | `query` |
| `GET /api/v1/search/listings` | `q` |
| `GET /api/v1/affiliates/search` | `q` |
| `GET /api/v1/authors/search` | `q` |
| `GET /api/v1/featured-adverts/search` | `q` |
| `GET /api/v1/services-solutions/search` | `search` |
| `GET /api/v1/buysell/search` | `search`, `q` |
| `GET /api/v1/services` | `search` |

Other public result endpoints using `q`, `query`, `search`, `keyword` or `term`
are also counted. Suggestions, popular, trending, admin searches and page 2+ are
not counted. Never send the query text to an analytics endpoint yourself.

### Reporting (web Super Admin only - not for the app)
```
GET /api/v1/admin/platform/analytics?range=7d&platform=app
Authorization: Bearer <super-admin jwt>
```
Currently returns `platform: app` metrics as `supported: false` for table
metrics. Do not display app traffic until `platform = app` events exist.

## 7. Real-time reporting

The web console auto-refreshes every 60 seconds and shows `generated_at`.
These reporting endpoints are for authorized administrators, not the customer
mobile app. ETag/304 support is not established. Responses are private/no-store;
the platform summary has a 45-second server cache. Do not cache customer timelines.

## 8. Privacy and retention

- Never send passwords, OTPs, tokens, card data, private messages or precise GPS
  in analytics. Credentials belong only in their documented authentication calls.
- Location is derived server-side from IP as approximate city/country only.
- Retention: traffic 90 days, platform activity 180 days (configurable).
- Sensitive customer logs require an explicitly authorized administrator and
  every access is audited.

## 9. QA recipe (isolated only)

```bash
curl -X POST http://127.0.0.1:8001/api/v1/traffic/track \
  -H "Content-Type: application/json" \
  -H "User-Agent: Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36" \
  -d '{"event_id":"00000000-0000-4000-8000-000000000001","session_id":"qa-session-0001","path":"/jobs/qa"}'
```

Expected: `202 {"status":"accepted"}` and one `traffic_events` row with
`device_type = mobile`. Never run this against production.

`202` also covers silently dropped bots, private paths and duplicate event IDs;
it does not prove persistence. Use the actual mobile HTTP User-Agent in acceptance:
some library/default agents may be filtered.

## 10. Maaz's actionable checklist

- [ ] Obtain the approved staging HTTPS API base URL; append `/api/v1` only once.
- [ ] Implement customer login, 2FA branching and refresh using the examples above.
      Store JWTs in OS secure storage; replace the token after refresh. On refresh
      rejection return to login; never loop retries or log the token.
- [ ] Generate a random session ID for each app session and a new event ID per
      screen view. Reuse that event ID only for retrying that same view.
- [ ] Send the exact pageview payload above (no proposed platform/version fields).
      Use a bounded retry queue with backoff for transient errors/429. Discard 422;
      collection must never block the screen.
- [ ] Omit referrer/title unless known to contain only public, non-personal data.
      Send public route paths without query strings or user identifiers.
- [ ] Trigger real business APIs; there is no generic platform-activity ingestion
      endpoint. Never synthesize successful booking/payment/posting events.
- [ ] In approved staging, verify one screen view, retry deduplication, excluded
      auth/admin screens, expired JWT/refresh, restricted login and 2FA.
- [ ] Ask backend QA to verify stored events; retain sanitized status, timestamp,
      app version and `X-Correlation-ID` as evidence. Never export auth bodies.
- [ ] Record app-only attribution as **blocked** until an approved backend contract
      supports it. Present app metrics as unavailable, not as verified zero.
- [ ] Return tested platform/build versions, endpoint results and open failures.
      Mobile integration sign-off remains pending Maaz's actual device tests.
