<?php

return [
    /*
    |--------------------------------------------------------------------------
    | AI Mutations Pilot Configuration (Stage 4B Spare Parts, 4D Charges, 4E Production, 4F Shippings)
    |--------------------------------------------------------------------------
    |
    | Enables strictly allowlisted, domain-service-backed execution for the
    | `spare_parts`, `charges`, `production`, and `shippings` pilot modules only when
    | AI_MUTATIONS_ENABLED=true, AI_MUTATIONS_EXECUTION_ALLOWED=true, and
    | explicit opt-in RBAC permissions are satisfied. Defaults remain disabled (false).
    |
    */

    'enabled' => (bool) env('AI_MUTATIONS_ENABLED', false),

    'stage' => '5a_data_entry_enabled',

    'execution_allowed' => (bool) env('AI_MUTATIONS_EXECUTION_ALLOWED', false),

    'allowed_modules' => ['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash'],

    'spare_parts' => [
        'max_bulk_items' => (int) env('AI_MUTATIONS_SPARE_PARTS_MAX_BULK_ITEMS', 0),
    ],

    'charges' => [
        'currency' => 'MAD',
        'max_single_charge_mad' => (float) env('AI_MUTATIONS_CHARGES_MAX_SINGLE_MAD', 5000000),
        'max_bulk_total_mad' => (float) env('AI_MUTATIONS_CHARGES_MAX_BULK_MAD', 25000000),
        'max_line_items' => (int) env('AI_MUTATIONS_CHARGES_MAX_LINES', 50),
        'max_unit_price_mad' => (float) env('AI_MUTATIONS_CHARGES_MAX_UNIT_PRICE_MAD', 100000),
        'max_weight_kg' => (float) env('AI_MUTATIONS_CHARGES_MAX_WEIGHT_KG', 500000),
        'max_bulk_items' => (int) env('AI_MUTATIONS_CHARGES_MAX_BULK_ITEMS', 0),
    ],

    'production' => [
        'currency' => 'MAD',
        'max_single_production_mad' => (float) env('AI_MUTATIONS_PRODUCTION_MAX_SINGLE_MAD', 5000000),
        'max_bulk_total_mad' => (float) env('AI_MUTATIONS_PRODUCTION_MAX_BULK_MAD', 25000000),
        'max_line_items' => (int) env('AI_MUTATIONS_PRODUCTION_MAX_LINES', 50),
        'max_unit_price_mad' => (float) env('AI_MUTATIONS_PRODUCTION_MAX_UNIT_PRICE_MAD', 100000),
        'max_weight_kg' => (float) env('AI_MUTATIONS_PRODUCTION_MAX_WEIGHT_KG', 500000),
        'max_boxes' => (int) env('AI_MUTATIONS_PRODUCTION_MAX_BOXES', 50000),
        'max_bulk_items' => (int) env('AI_MUTATIONS_PRODUCTION_MAX_BULK_ITEMS', 0),
    ],

    'shippings' => [
        'currency' => 'MAD',
        'max_single_shipping_mad' => (float) env('AI_MUTATIONS_SHIPPINGS_MAX_SINGLE_MAD', 5000000),
        'max_bulk_total_mad' => (float) env('AI_MUTATIONS_SHIPPINGS_MAX_BULK_MAD', 25000000),
        'max_line_items' => (int) env('AI_MUTATIONS_SHIPPINGS_MAX_LINES', 50),
        'max_unit_price_mad' => (float) env('AI_MUTATIONS_SHIPPINGS_MAX_UNIT_PRICE_MAD', 100000),
        'max_weight_kg' => (float) env('AI_MUTATIONS_SHIPPINGS_MAX_WEIGHT_KG', 500000),
        'max_boxes' => (int) env('AI_MUTATIONS_SHIPPINGS_MAX_BOXES', 50000),
        'max_bulk_items' => (int) env('AI_MUTATIONS_SHIPPINGS_MAX_BULK_ITEMS', 0),
    ],

    'data_entry' => [
        'enabled' => true,
        'max_bulk_items' => (int) env('AI_MUTATIONS_DATA_ENTRY_MAX_BULK_ITEMS', 0),
        'chunk_size' => (int) env('AI_DATA_ENTRY_CHUNK_SIZE', 100),
        'sync_threshold' => (int) env('AI_DATA_ENTRY_SYNC_THRESHOLD', 100),
        'preview_rows' => (int) env('AI_DATA_ENTRY_PREVIEW_ROWS', 20),
        'max_chunks_per_job' => (int) env('AI_DATA_ENTRY_MAX_CHUNKS_PER_JOB', 50),
        'chunk_memory_mb' => (int) env('AI_DATA_ENTRY_CHUNK_MEMORY_MB', 192),
        'chunk_time_budget_seconds' => (int) env('AI_DATA_ENTRY_CHUNK_TIME_BUDGET_SECONDS', 45),
        'staging_disk' => 'local',
        'staging_directory' => 'private/ai_data_entry_batches',
        'allow_synthetic_in_production' => false,
    ],

    'trash' => [
        'max_bulk_items' => (int) env('AI_MUTATIONS_TRASH_MAX_BULK_ITEMS', 500),
        'sync_threshold' => (int) env('AI_MUTATIONS_TRASH_SYNC_THRESHOLD', 50),
    ],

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
