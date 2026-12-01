<?php

// EA-4 (P-03): how long Dot.Memory keeps what platforms write. Applied daily by `memory:retention` (on the essential
// cron list, like participation:prune). Participation rows have their own window (config/participation.php).
// The defaults are the owner-reviewable starting point: long enough for the loop to learn from a year of history and
// see seasonal recurrence, short enough that nothing is kept forever. Set a value to 0 to keep that table forever.
return [
    'loop_records_days' => (int) env('MEMORY_LOOP_RETENTION_DAYS', 730),
    'ops_incidents_days' => (int) env('MEMORY_INCIDENT_RETENTION_DAYS', 1095),
    'record_revisions_days' => (int) env('MEMORY_REVISION_RETENTION_DAYS', 365),
    'recall_events_days' => (int) env('MEMORY_RECALL_EVENT_RETENTION_DAYS', 365),

    // Rows per delete statement. Each chunk is its own short transaction, so a large first sweep on the shared host's
    // SQLite file never holds the write lock long enough to block the loop's writes (the Dot.Design lesson).
    'chunk' => (int) env('MEMORY_RETENTION_CHUNK', 500),
];
