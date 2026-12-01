<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that keep running while the order is in force (matched against the command
    // or name). Dot.Memory sends no scheduled email, so the list holds the two jobs the owner approved with EA-1
    // (2026-12-01) as exceptions, both once a day and light:
    //   participation:prune     the POPIA retention sweep promised in docs/participation-api.md; pausing it means
    //                           personal participation rows outlive their retention window.
    //   memory:backup-database  the nightly on-host copy of the SQLite store the whole ecosystem's memory lives in.
    //   memory:retention        EA-4: the retention windows for loop records, incidents and revisions (POPIA).
    //   memory:scan-sla-breaches EA-7: it now notifies operators (bell and mail) of a governance-tier breach, which is
    //                           exactly the kind of job the order keeps.
    // Never let this list fall back to empty without the owner saying so: EssentialCronTest checks both are here.
    'essential' => [
        'participation:prune',
        'memory:backup-database',
        'memory:retention',
        'memory:scan-sla-breaches',
    ],
];
