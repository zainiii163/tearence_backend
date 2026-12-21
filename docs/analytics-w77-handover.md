# W7.7 final analytics coverage and handover

Date: 2026-12-21. Isolated QA database `wwa_qa_w1`; production frontend build
served locally on port 3001 with PHP app servers on 8001–8003. No production
access, commit, push, merge or deployment.

Evidence labels: **HTTP** = real endpoint through routing/middleware/controller/
database (in-process); **Browser** = compiled build in the in-app browser;
**Test** = focused automated check. No fixture-only check is called end-to-end.

## Results

| # | Item | Result | Evidence |
|---|---|---|---|
| 1 | Real impressions + view/click/impression coverage | **PASS (listing) / BLOCKED (all categories)** | HTTP: `POST /analytics/track-event` accepts `impression`; the second identical impression returns 200 without a row (cache-key dedupe per viewer/listing/day); the summary metric equals 1. View and click rows were also verified. The listing endpoint is the only category writing `listing_analytics`; banners, vehicles, books, sponsored and promoted adverts use separate counters/tables that the unified metric does not aggregate. Cross-category impression coverage is therefore not established. |
| 2 | All supported public search workflows | **PASS (6) / FAIL (buysell)** | HTTP: `search/services` (`query`), `search/listings` (`q`), `affiliates/search` (`q`), `authors/search` (`q`), `featured-adverts/search` (`q`) and `services-solutions/search` (`search`) each log exactly one first-page search (hash + length, never text); page 2 adds none. Suggestions, popular, trending, admin and pagination are excluded. `GET /buysell/search` returns **500** (`BuySellController::search` does not exist); it is excluded and remains broken. |
| 3 | Authoritative payment mappings | **PASS (mapped) / unsupported labelled** | Book payments use `pending/completed/failed/refunded`; crypto uses `finished/confirmed/completed/paid/success` (success), `waiting/confirming/sending/partially_paid` (pending), `failed/expired/cancelled` (failed), `refunded`; mocked crypto is excluded. Any other real status is counted in **Unclassified payment records**. A source table lacking the required status column is reported in `missing_sources` and the metric is marked unsupported, not zero. |
| 4 | Mobile viewport + auto-refresh | **PASS** | Browser: 390 px render of Platform Analytics and Customer Troubleshooting had `scrollWidth == clientWidth` (no horizontal overflow); cards stack. Auto-refresh: 1 summary request on load, 2 after 70 s, confirming the 60 s interval. The 390 px check uses a same-origin iframe because the browser toolset has no viewport emulation; it is not a physical device. |
| 5 | Stable QA accounts retained | **PASS** | Three accounts created and retained: `w77.super@example.test` (customer super admin), `w77.basic@example.test` (customer), `w77.useradmin@example.test` (users-table admin). Credentials are stored outside the repository at `C:\Users\zainii\AppData\Local\Temp\opencode\w77-qa-accounts.txt`. Not deleted; cleanup requires explicit approval. |
| 6 | Maaz contract + shared-file handoff | **PASS (docs) / BLOCKED (Session 1)** | Mobile contract and commit plan updated. Session 1 integration confirmation is still pending; no commit was prepared. |
| 7 | AWS performance/location/infrastructure dependencies | **PASS (documented) / BLOCKED (infrastructure)** | Documented below. Real ingress ranges, origin restrictions and geolocation provider access remain unconfirmed. |

## Manual acceptance URLs

Runtime left running for manual testing (staging-like local QA):

- Sign in: `http://127.0.0.1:3001/Login`
- Platform analytics: `http://127.0.0.1:3001/admin/platform-analytics`
- Customer troubleshooting: `http://127.0.0.1:3001/admin/troubleshooting`
- Traffic analytics: `http://127.0.0.1:3001/admin/traffic`

Use the accounts above. These are local backend servers started with
`APP_ENV=testing` and `DB_DATABASE=wwa_qa_w1`; they are not staging or production.

## Advert tracking coverage

| Category | Tracking endpoints | Storage | Unified metric |
|---|---|---|---|
| Listing (unified) | `analytics/track-event` view/click/impression/... | `listing_analytics` | Views, clicks, impressions verified |
| Vehicles | vehicle view/click endpoints | vehicle counters | Not included |
| Banners | banner track-view/track-click | banner tables/counters | Not included |
| Sponsored | sponsored track-view | sponsored tables | Not included |
| Promoted | promoted track-click | promoted tables | Not included |
| Books | book views | book tables/counters | Not included |
| Affiliate | affiliate track-click/share | affiliate tables | Not included |

The metric is therefore a **listing-only** view/click/impression count, not total
advert activity across the marketplace.

## AWS / infrastructure dependencies

- **Ingress:** request path (client → CloudFront → ALB → Nginx → PHP) and source
  CIDRs are unconfirmed. `TRUSTED_PROXIES` must list only approved hops; blank
  trusts none and can make HTTPS/client IP wrong. Direct origin access should be
  blocked by security groups. No ranges are asserted here.
- **Performance:** summary latency is host-dependent (30-day service 1.9–4.6 s;
  in-process HTTP 6.6 s cold, 0.68 s for 7 days, 8 queries). Production needs
  measured DB latency, connection pooling, shared cache and a staging SLO before
  claiming a target. The 45-second summary cache should use a shared store.
- **Location:** approximate city/country uses the existing `stevebauman/location`
  provider; deployment needs outbound network access, any provider credentials,
  latency/rate limits and privacy approval for the lookup. No GPS is used.
- **Scheduler:** retention jobs (traffic 90 days, activity 180 days at 02:10/02:20)
  need one designated node; `withoutOverlapping` is not `onOneServer`.
- **Storage:** analytics is database-only (no S3 dependency). Backups and the
  legacy `login_logs` retention require infrastructure approval.
- **Mobile:** no app attestation or `app_version`; attribution is client-declared.

## Verification totals

- `AnalyticsCorrectionsTest`: **13 passed, 106 assertions**.
- Earlier W7.6 targeted backend suite (before the W7.7 additions): 75 passed,
  244 assertions; the W7.6 evidence remains valid for unchanged behavior.
- Frontend analytics suites: 30 passed across 5 suites (W7.6, unchanged UI except
  the category list already tested).

## Retained QA data

The W7.6 benchmark dataset (100 customers, 10,000 pageviews, 5,000 activity rows)
and the three W7.7 accounts remain in `wwa_qa_w1`. Nothing was cleaned up.
