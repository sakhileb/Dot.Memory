<?php

// The ecosystem API (Sanctum bearer tokens): who may do what, and how fast. EA-2.
return [

    // Each route group needs one ability. A token holds only what its caller needs; '*' still satisfies every
    // ability (Sanctum's rule), so the tokens issued before EA-2 keep working until they are rotated through the
    // provision workflows with a profile below.
    'abilities' => [
        'intelligence:write' => 'Record loop events, decisions, actions and outcomes.',
        'intelligence:read' => 'Ask for the context pack about a subject.',
        'ops:write' => 'Create and update incident archives.',
        'ops:read' => 'List incidents and ask for signature recall.',
        'guardian:read' => 'Read the dot-guardian/v1 health report.',
    ],

    // Named sets the provision workflows hand out, so nobody types ability lists by hand.
    'profiles' => [
        'guardian' => ['ops:write', 'ops:read', 'guardian:read', 'intelligence:write', 'intelligence:read'],
        'central' => ['intelligence:write', 'intelligence:read', 'ops:write', 'ops:read'],
        'reporter' => ['intelligence:write', 'ops:write'],
        'reader' => ['intelligence:read', 'ops:read'],
    ],

    // Requests per minute per token. Generous for the loop's real traffic, low enough that a runaway or stolen
    // token cannot flood the store.
    'rate_limit_per_minute' => (int) env('MEMORY_API_RATE_LIMIT', 300),

    // Days until a newly provisioned token expires (the provision workflows default to this).
    'token_days' => (int) env('MEMORY_API_TOKEN_DAYS', 365),
];
