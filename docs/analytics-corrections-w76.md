# W7.6 targeted analytics corrections

Date: 2026-12-21. Scope is exactly the W7.5 documented gaps; no new broad audit.
Environment: isolated QA database `wwa_qa_w1`, production frontend build served
locally at `127.0.0.1:3001` with three PHP app servers. No production access,
commit, push, merge or deployment.

## Evidence labels

- **HTTP** = real Laravel endpoint exercised in-process (routing, middleware,
  controller, database), asserting created rows. Not browser E2E.
- **Browser** = compiled production build in the in-app browser against the real
  QA API.
- **Test** = focused automated test of the corrected logic/source.
- Fixture-only and code-only checks are never labelled end-to-end.

## Results

| # | Correction | Result | Evidence |
|---|---|---|---|
| 1 | Allowlisted, sanitized error summaries | **PASS** | Activity metadata is now an allowlist (validated query hash, lengths, target id, login-log id, enum guard/capability/endpoint). Error code/summary are generated from HTTP status, never response text; logger debug messages omit exception text. Test: a 422 response containing `password=… otp=… token=…` stored `http_422` / `Validation failed`, and arbitrary metadata was dropped. |
| 2 | Submitted searches only; services 500 | **PASS** | Real `GET /search/services?query=…` now returns 200. Root cause: `$request->query` (InputBag) was passed to `Service::searchWords(?string)`. Logging now requires an allowlisted result path (`search/services`) and page 1. Suggestions, admin customer search and page 2 create no search event; the term is stored only as SHA-256 hash + length. |
| 3 | Real advert impression/view/click ingestion | **PASS for view/click; BLOCKED for impressions** | HTTP: `POST /analytics/track-event` wrote `view` and `click` rows for a listing. Click previously returned 401 because the controller checked the default guard while `jwt.auth` authenticated the customer guard; fixed. No `impression` event exists in the endpoint contract (returns 400), so impressions are not established. |
| 4 | Range-wide active users; exclude admin activity | **PASS** | Active users now counts range-wide distinct customer `(actor_type, actor_id)` instead of summing daily distinct IDs, excludes non-customer identities, `admin_access`, and `source=admin` rows. Test: two days of the same customer = 1; admin-identity and admin-action rows excluded. |
| 5 | Payment status separation | **PASS (test)** | Four metrics: successful, pending, failed, refunded. Book payments use their enum; crypto uses finished/confirmed/completed vs waiting/confirming/sending vs failed/expired; mocked crypto rows are excluded. Test with one row per bucket asserted 2/2/2/2. Verified-payment references default to `completed`; provider-specific taxonomies may need extension. |
| 6 | Frontend category alignment | **PASS** | Backend returns `filter_categories` = the nine validated categories; panel renders exactly those options. Browser: dropdown showed accounts, traffic, adverts, content, jobs, marketplace, payments, admin, other; choosing traffic sent `category=traffic` and rendered only pageviews/sessions. Frontend test updated. |
| 7 | Login dedupe; DB filtering/pagination | **PASS** | Mirrors carry a unique `login_log_id`; the timeline SQL-unions activity and login sources, filters before pagination, and paginates at the database. Test with 1,025 rows: 25 filtered events, page 3 has 5, pages do not overlap, total 25. Browser: `event_type=login` returned one deduplicated login, “Page 1 of 1 · 1 total”. |
| 8 | Real workflow verification | **PASS (HTTP integration)** | Posting `POST /business` → 201 row. Venue booking `POST /events-venues/{id}/book` → pending row, owner confirms. Vehicle enquiry endpoint → `vehicle_enquiries` row (after fixing `{id}` vs `Vehicle $vehicle` binding that wrote null `vehicle_id`). Job application `POST /jobs/{id}/apply` → `job_applications` row. Book purchase endpoints: free claim completed + download; paid purchase created pending. Payment settlement is not claimed. |
| 9 | Validated website/app attribution | **PASS (contract)** | Optional `platform` on traffic payload (`website` default, `app` accepted, invalid 422) and `X-Analytics-Platform` for server-side activity. Migration adds `traffic_events.platform` with a `website` default (applied to QA only). Browser: an app-attributed pageview posted through the real endpoint appeared under App as 1 pageview/1 session. Client-declared label, not device proof; no app version; mobile app still not integrated. |
| 10 | Summary query optimization + latency | **PASS with caveat** | Batched all daily source aggregates into one UNION (plus one schema-metadata query): 134 → 8 queries on 10,000 pageviews / 5,000 activity rows / 100 customers. Service 30d: 1.88–4.60 s across runs (earlier warm runs 0.35–0.53 s); in-process HTTP 30d 6.61 s cold, 7d 0.68 s. Local host is noisy; no staging SLO was agreed. |
| 11 | JWT provider binding | **PASS** | A valid customer token carries `prv = sha1(Customer::class)`. Forged tokens with `prv = sha1(User::class)` or no `prv` returned 401 on analytics; users-table tokens still work on `jwt.any` routes. `BoundJwtIdentity` verifies with the installed JWT library and selects the guard whose provider model matches. Legacy `jwt.auth` routes retain their separate behavior. |

## Verification totals

- Backend targeted suite (9 classes): **75 passed, 244 assertions**.
- `AnalyticsCorrectionsTest` after the final query-hash restoration:
  **11 passed, 62 assertions**.
- Frontend analytics suites: **30 passed across 5 suites**.
- Production build: **compiled successfully** with the corrected panel.

## Browser evidence

- Category dropdown/filter: verified as above.
- App attribution: App platform showed pageviews 1, sessions 1; posts showed
  “Unavailable · Source records do not carry reliable platform attribution.”
- Timeline: `event_type=login` → one deduplicated event, 1 total.
- Screenshots: `…browser-exports\fc11e61b82d0e199f2b5ce1bcb2a482268c06b40ae9be2b542c31d58136d6f27\97f8c6b4-6b84-4e18-856a-8e6c37786b92\0\screenshot.jpeg` (timeline),
  `…\dba56c61-b304-43c5-b7ca-2add8c9074da\0\screenshot.jpeg` (platform analytics).

## Preservation

SHA-256 comparison before/after this work: **77 files unchanged** (71 existing
migrations, `TrustProxies.php`, `config/trustedproxy.php`, and Session 1
controllers/routes). Shared-file ownership remains as stated in the W7.5 commit
plan; no commits were made.

## Retained QA data

The representative benchmark data (100 customers, 10,000 pageviews, 5,000 activity
rows) remains in `wwa_qa_w1` for reproducibility. The temporary browser login
account was removed after verification; no credentials remain.

## Remaining limitations

- Impressions are not implemented or measured; view/click coverage varies by advert type.
- App attribution is self-declared; `app_version`/device attestation and actual mobile integration are absent.
- Legacy `login_logs` still retain raw IP/UA/coordinates with no approved retention policy.
- Payment statuses outside the mapped vocabularies are not classified.
- Latency is measured locally, not against a staging SLO; the 45-second summary cache remains.
- Timeline legacy-mirror fallback relies on matching time/event/guard for unlinked old rows.
