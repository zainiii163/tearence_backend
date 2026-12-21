# Legacy login-log privacy / retention proposal

**For approval only — no deletion, schema change or retention job implemented.**

## Current state

`login_logs` stores email/actor identifiers, raw IP, full user agent, latitude/
longitude, status/failure reason and free-form metadata with no automatic expiry.
It supports login history/security alerts. The new timeline maps country/city and
status rather than returning raw IP, UA or coordinates, but legacy storage remains.
The separate traffic and activity retention commands do not prune `login_logs`.

## Recommended policy for review

| Data | Proposed treatment (not an approved policy) |
|---|---|
| Raw IP and full UA | Limit online retention to 30 days for incident investigation |
| Precise coordinates | Stop collecting unless a documented security need is approved; prefer country/city |
| Normalized login outcome, actor, approximate location | 180 days online, subject to legal/security needs |
| Longer incident evidence | Case-specific restricted archive/legal hold; avoid indefinite blanket retention |
| Free-form metadata and error text | Allowlist fields and scrub values; never credentials or message bodies |
| Backups/exports | Define expiry and access separately; primary-row deletion does not purge backups |

Email, stable actor IDs and hashed identifiers remain personal/pseudonymous data;
hashing alone is not anonymization. Search hashes also need access/retention controls.

## Required approval and implementation

1. Security/support owner confirms investigation needs and alert dependencies.
2. Privacy/legal owner approves purpose, durations, legal holds, deletion requests,
   backup handling and any geolocation provider disclosure.
3. Operations owner confirms capacity, ownership and monitoring.
4. Implement a separate reviewed migration/command with dry-run counts, batched
   deletes/redaction, explicit hold exclusions, bounded runtime and aggregate audit
   output. Existing prune commands have no dry-run; do not repurpose them blindly.
5. Test on approved staging data; ensure admin alerting and troubleshooting still
   work. Run only after a recoverable backup and signed execution approval.

Keep access least-privileged and audited, encrypt storage/backups through the
existing infrastructure controls, and exclude secrets from support exports.
Approval record: security owner ___; privacy owner ___; operations owner ___;
durations/holds ___; approval date ___; implementation ticket ___.
