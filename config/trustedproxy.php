<?php

return [
    // Comma-separated proxy source IPs/CIDRs. Blank means trust no proxies.
    // Populate per environment only after confirming the complete ingress path.
    // Wildcards and /0 ranges are rejected by TrustProxies.
    'proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
        static fn (string $value): bool => $value !== ''
    )),
];
