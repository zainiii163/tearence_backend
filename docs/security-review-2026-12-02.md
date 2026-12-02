# WWA security review — 2 December 2026

This is a targeted code review, dependency audit and regression pass, not a penetration-test certificate. Scanner findings need reproducible evidence and an impact assessment.

## Changes in this release

- Validate shared uploads using detected MIME types; generate extensions from detected content rather than uploaded names. Reject executable/HTML/SVG content, malformed base64, excessive encoded sizes and images over 25 million pixels. Supported image, PDF and media uploads remain available.
- Use detected extensions in the other public upload controllers. Block PHP and other executable paths in upload directories, including double extensions.
- Deny dotfiles, dependency manifests and common backup/database extensions at the web server before application routing.
- Add API security headers, restrict JSON response content policy, and hide internal details from production JSON server errors.
- Require HTTPS session cookies by default in production; retain HttpOnly and SameSite=Lax. Stop trusting forwarded host headers.
- Add throttles to legacy web login, password recovery and OTP routes. Existing API throttles and owner/admin middleware remain in place.
- Require a real, active, in-stock store product before creating an order. Use server-side prices and the existing 3% store fee. Reject demo products and arbitrary client-priced orders. Verify the actual order currency when confirming payment.
- Disable purchase controls on example catalogue samples.
- Update Filament 3.3.58 to 3.3.60 and compatible dependency patches, including Symfony, Guzzle and frontend transitive dependencies. No Laravel or React Router major migration is included.

## Verification

- Production was confirmed to have debug disabled before changes; session cookie secure default was previously unset.
- 56 backend regression tests passed, then an additional production-error-redaction test passed with the seven security tests re-run. Coverage includes record ownership, payment verification, signed webhooks, store fees and upload rejection. Tests use transactions, never database reset traits.
- 12 targeted frontend tests passed and the production build passed.
- Production dependency audit before patches: 23 frontend findings, including one critical; after patches: six findings (one high, five moderate), no critical. The audit measures dependency advisories, not proven browser exploits.
- Backend audit no longer reports the previous Filament or Symfony findings. Laravel framework advisories remain.

## Remaining work / limits

1. **High priority:** migrate Laravel 10 to a supported, patched framework release, with compatible PHP/hosting and package validation. Laravel 10's security support ended on 4 February 2025. The current audit reports five Laravel advisories, including overlapping email-rule reports; applicability varies (production debug is disabled, and the task concurrency API is not used here). Patch-level updates cannot clear these framework findings.
2. **High priority:** upgrade React Router to a patched major release (audit currently recommends 7.18.7). Current advisories include redirect normalization and route-matching resource exhaustion. Test the full routing/auth flow during that migration.
3. Upgrade or replace i18next/http-backend and React Quill/Quill to resolve the five remaining moderate frontend advisories. Public rich HTML is already passed through DOMPurify; that does not make every editor advisory irrelevant.
4. Existing frontend CSP permits inline scripts and eval for compatibility. Tightening it requires a staged compatibility check of advertising, Firebase, checkout and maps; it was not silently tightened in this release.
5. All upload endpoints, private document access, account workflows and third-party integrations need the independent company's wider assessment. No malware scanning or WAF coverage is asserted by this review.
6. Production read-only verification is performed after deployment. No real payments, destructive scans, bulk account changes or customer-data exports are part of this review.

## Primary references

- https://github.com/filamentphp/filament/security/advisories/GHSA-qvqf-qc49-v7f8 (patched in Filament 3.3.59 and later).
- https://laravel.com/docs/10.x/releases#support-policy
- Exact advisory lists can be reproduced with `composer audit --locked --no-dev` and `npm audit --omit=dev` in the respective repositories.
