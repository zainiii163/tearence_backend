# Super Admin analytics & troubleshooting walkthrough

For **Clive, Rizky, Vikas and Shihab**. Use the approved staging URL and your
individually authorized account. Release approval is still pending.

## Platform analytics (about two minutes)

1. Sign in and open **Super Admin → Platform Analytics**, or
   `/admin/platform-analytics`.
2. Choose **Today**, **7 days**, **30 days**, or a custom date range.
3. Select a metric category and **Website** / **All platforms**. The **App** option
   is not evidence of mobile integration; unavailable metrics are not zero.
4. Read cards alongside their source/availability information, daily series,
   category breakdown and recent activity. Note the displayed **Last updated** time
   (client fetch time, not necessarily the API's cached `generated_at`).
5. Reselect a date preset to reload. The panel is designed to refresh every 60 seconds
   while visible; summaries may reuse a 45-second cache. Real-browser interval
   acceptance remains outstanding.
6. Use `/admin/traffic` for the existing traffic workspace.

Interpretation: searches currently include suggestions/admin searches; active users
are summed daily counts; "Verified payments" is not a fully status-filtered KPI.
Views/clicks cover recorded listing analytics, not proven coverage of all adverts.
Do not use these provisional counts for financial reconciliation.

## Customer troubleshooting (about three minutes)

1. Open **Customer Troubleshooting**, or `/admin/troubleshooting`.
2. Search by name, email, mobile or customer ID (minimum two characters).
3. Select the correct customer; confirm ID and account details before investigating.
4. Review email/phone/KYC status and the event timeline.
5. Enter an event type such as `login`, `login_failed`, `posting_activity` or
   `admin_access`; choose dates and click **Apply filters**. **Reset** clears filters.
6. Read HTTP status, failure code, timestamp and correlation ID. A posting event
   is an attempt: check status and the authoritative business record for success.
7. Use pagination. Login and activity sources may show the same login twice;
   the timeline is capped per source and is not an exhaustive audit export.

Your access is audited. Approximate location is not precise GPS. Do not copy
customer details, error bodies or credentials into general team chats.

## When something fails

- **401:** sign in again.
- **403:** ask the authorized access administrator; don't work around permissions.
- **Unavailable:** record the metric/reason; it does not mean zero activity.
- Slow/error response: retry once and record workspace, selected filters,
  timestamp/timezone, HTTP status and correlation ID. Share a redacted screenshot
  through the team's approved support channel.

Demo sign-off: name ___; staging build ___; analytics opened ___; customer search/
filters reviewed ___; open issues ___. Mobile layout and browser refresh evidence
remain pending; this walkthrough does not claim they passed.
