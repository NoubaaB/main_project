<?php

return [
    /*
    |--------------------------------------------------------------------------
    | AI Mutations Pilot Configuration (Stage 4B — Spare Parts Pilot)
    |--------------------------------------------------------------------------
    |
    | Stage 4B enables strictly allowlisted, domain-service-backed execution for
    | the `spare_parts` module only when AI_MUTATIONS_ENABLED=true and explicit
    | opt-in RBAC permissions are satisfied. Default remains disabled (false).
    |
    */

    'enabled' => (bool) env('AI_MUTATIONS_ENABLED', false),

    'stage' => '4b_spare_parts_pilot',

    'execution_allowed' => (bool) env('AI_MUTATIONS_EXECUTION_ALLOWED', false),

    'allowed_modules' => ['spare_parts'],

    'proposal_ttl_minutes' => (int) env('AI_MUTATIONS_PROPOSAL_TTL_MINUTES', 10),

    'bulk_proposal_ttl_minutes' => (int) env('AI_MUTATIONS_BULK_PROPOSAL_TTL_MINUTES', 30),

    'high_impact_row_threshold' => 10,

    'sync_bulk_threshold' => (int) env('AI_MUTATIONS_SYNC_BULK_THRESHOLD', 10),

    'bulk_chunk_size' => (int) env('AI_MUTATIONS_BULK_CHUNK_SIZE', 25),

    'high_value_mad_threshold' => (float) env('AI_MUTATIONS_HIGH_VALUE_MAD_THRESHOLD', 10000),

    'audit_retention_years' => 7,

    'audit_anchor_key' => env('AI_MUTATION_AUDIT_ANCHOR_KEY'),

    'queue_connection' => env('AI_MUTATIONS_QUEUE_CONNECTION', 'database'),

    'queue_name' => env('AI_MUTATIONS_QUEUE_NAME', 'ai-mutations'),

    'max_retries' => 1,

    'failed_row_export' => [
        'disk' => 'local',
        'directory' => 'private/ai_mutation_exports',
        'retention_hours' => 24,
    ],

    'prohibited_operations' => [
        'hard_delete',
        'raw_sql',
        'generic_eloquent',
    ],
];
