<?php

use App\Sso\MemoryProvisioner;

/*
 * Dot.Memory's policy for the shared InfoDot sign-in package (packages/dot-sso-client, EA-3). Merged over the package's
 * own defaults. Off until the host .env sets DOTSSO_ENABLED=true with the client id and secret InfoDot prints once.
 */
return [
    'provisioner' => MemoryProvisioner::class,

    // Accounts are granted by the owner, never created at sign-in (MemoryProvisioner::create returns null as well).
    'auto_provision' => false,

    'landing' => '/dashboard',

    'deep_link' => [
        'allow' => ['#^/#'], // same-origin paths only (the package refuses anything else); the deny list below wins
        'deny' => ['#^/(sso|login|register|logout|forgot-password|reset-password|auth|oauth|two-factor-challenge|user/confirm)(/|\?|$)#i'],
    ],

    // Machine and probe routes that never involve a person's sign-in.
    'allow_paths' => ['up/scheduler', 'csp-report'],
];
