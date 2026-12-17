<?php

return [
    /*
    |--------------------------------------------------------------------------
    | AI Mutations Safety Foundation (Stage 4A)
    |--------------------------------------------------------------------------
    |
    | Stage 4A establishes the non-executable mutation proposal lifecycle,
    | RBAC opt-in gates, canonical integrity hashing, and append-only audit
    | logging. Actual business execution remains disabled at this stage.
    |
    */

    'enabled' => (bool) env('AI_MUTATIONS_ENABLED', false),

    'stage' => '4a_foundation_non_executable',

    'execution_allowed' => false,

    'proposal_ttl_minutes' => (int) env('AI_MUTATIONS_PROPOSAL_TTL_MINUTES', 10),

    'bulk_proposal_ttl_minutes' => (int) env('AI_MUTATIONS_BULK_PROPOSAL_TTL_MINUTES', 30),

    'high_impact_row_threshold' => 10,

    'audit_retention_years' => 7,

    'queue_connection' => env('AI_MUTATIONS_QUEUE_CONNECTION', 'database'),

    'queue_name' => env('AI_MUTATIONS_QUEUE_NAME', 'ai-mutations'),

    'max_retries' => 1,

    'prohibited_operations' => [
        'hard_delete',
        'raw_sql',
        'generic_eloquent',
    ],
];
