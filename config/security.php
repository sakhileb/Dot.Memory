<?php

return [
    /*
    | Strict-Transport-Security max-age in seconds, sent on HTTPS responses only. 0 turns it off. Subdomains are
    | deliberately not included (no includeSubDomains, no preload): sibling platforms on other subdomains manage
    | their own. Raise it once the site has been stable on HTTPS.
    */
    /*
    | EA-8: send the Content-Security-Policy as enforced (true) or report-only (false). Report-only is the break-glass
    | if a page turns out to need something the policy refuses; violations are reported to /csp-report either way.
    */
    'csp_enforce' => (bool) env('SECURITY_CSP_ENFORCE', true),

    'hsts_seconds' => (int) env('SECURITY_HSTS_SECONDS', 15552000),   // 180 days
];
