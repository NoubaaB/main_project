<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Proactive AI Agent Configuration (Read-Only Monitoring & Proposals)
    |--------------------------------------------------------------------------
    |
    | Controls scheduled and event-driven read-only ERP monitoring, alert
    | deduplication/cooldowns, daily summary reports, and proposal staging.
    | All proactive features default to disabled (false). No autonomous ERP
    | writes are permitted; any staged proposals must pass human confirmation.
    |
    */

    'enabled' => (bool) env('AI_PROACTIVE_ENABLED', false),

    'allow_in_production' => (bool) env('AI_PROACTIVE_ALLOW_IN_PRODUCTION', false),

    'event_driven_enabled' => (bool) env('AI_PROACTIVE_EVENT_DRIVEN_ENABLED', false),

    'daily_report_enabled' => (bool) env('AI_PROACTIVE_DAILY_REPORT_ENABLED', false),

    'daily_report_email_enabled' => (bool) env('AI_PROACTIVE_DAILY_REPORT_EMAIL_ENABLED', false),

    'unsloth_narrative_enabled' => (bool) env('AI_PROACTIVE_UNSLOTH_NARRATIVE_ENABLED', false),

    'cooldown_minutes' => (int) env('AI_PROACTIVE_COOLDOWN_MINUTES', 240),

    'event_throttle_seconds' => (int) env('AI_PROACTIVE_EVENT_THROTTLE_SECONDS', 120),

    'daily_report_time' => (string) env('AI_PROACTIVE_DAILY_REPORT_TIME', '07:30'),

    'retention_days' => (int) env('AI_PROACTIVE_RETENTION_DAYS', 90),

    'monitors' => [
        'low_spare_parts' => [
            'enabled' => true,
            'permission' => 'spare_parts.view',
            'module' => 'spare_parts',
            'limit' => 50,
            'cooldown_minutes' => (int) env('AI_PROACTIVE_COOLDOWN_MINUTES', 240),
        ],
        'overdue_invoices' => [
            'enabled' => true,
            'permissions_any' => ['invoices.view', 'supplier_invoices.view'],
            'module' => 'invoices',
            'due_soon_days' => 7,
            'limit' => 50,
            'cooldown_minutes' => (int) env('AI_PROACTIVE_COOLDOWN_MINUTES', 240),
        ],
        'inventory_discrepancies' => [
            'enabled' => true,
            'permission' => 'inventories.view',
            'module' => 'inventory',
            'lookback_days' => 30,
            'variance_threshold_pct' => 2.0,
            'variance_threshold_kg' => 10.0,
            'limit' => 50,
            'cooldown_minutes' => (int) env('AI_PROACTIVE_COOLDOWN_MINUTES', 240),
        ],
    ],

    'event_source_map' => [
        'spare_parts' => ['low_spare_parts'],
        'spare_part_movements' => ['low_spare_parts'],
        'invoices' => ['overdue_invoices'],
        'supplier_invoices' => ['overdue_invoices'],
        'payments' => ['overdue_invoices'],
        'inventories' => ['inventory_discrepancies'],
        'detail_inventories' => ['inventory_discrepancies'],
    ],

    'proposals' => [
        'allow_executable_execution' => false,
        'supported_modules' => ['spare_parts', 'charges', 'inventory'],
    ],

    'mail' => [
        'recipients' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('AI_PROACTIVE_REPORT_RECIPIENTS', ''))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Real-time Change Intelligence & Web Push Alerting (Stage 6)
    |--------------------------------------------------------------------------
    |
    | All runtime flags default to disabled (false). Web Push payloads always
    | remain generic in lock-screen mode without sensitive domain values.
    |
    */
    'change_intelligence' => [
        'enabled' => (bool) env('AI_PROACTIVE_CHANGE_INTELLIGENCE_ENABLED', false),
        'ai_enabled' => (bool) env('AI_PROACTIVE_CHANGE_AI_ENABLED', false),
        'debounce_seconds' => (int) env('AI_PROACTIVE_CHANGE_DEBOUNCE_SECONDS', 5),
        'max_batch_size' => (int) env('AI_PROACTIVE_CHANGE_MAX_BATCH_SIZE', 100),
        'bulk_mute_threshold' => (int) env('AI_PROACTIVE_CHANGE_BULK_MUTE_THRESHOLD', 15),
        'cooldown_seconds' => (int) env('AI_PROACTIVE_CHANGE_COOLDOWN_SECONDS', 180),
        'evaluation_timeout_seconds' => (int) env('AI_PROACTIVE_CHANGE_TIMEOUT_SECONDS', 20),
        'circuit_breaker_failure_threshold' => (int) env('AI_PROACTIVE_CIRCUIT_BREAKER_THRESHOLD', 3),
        'circuit_breaker_cooldown_seconds' => (int) env('AI_PROACTIVE_CIRCUIT_BREAKER_COOLDOWN', 300),
        'retention_days' => (int) env('AI_PROACTIVE_CHANGE_RETENTION_DAYS', 90),
    ],

    'web_push' => [
        'enabled' => (bool) env('AI_PROACTIVE_WEB_PUSH_ENABLED', false),
        'min_severity' => (string) env('AI_PROACTIVE_WEB_PUSH_MIN_SEVERITY', 'warning'),
        'ttl_seconds' => (int) env('AI_PROACTIVE_WEB_PUSH_TTL', 3600),
        'domain_dedup_window_seconds' => (int) env('AI_PROACTIVE_WEB_PUSH_DEDUP_SECONDS', 45),
        'generic_lockscreen_mode' => true,
        'click_through_param' => 'ai_alert',
    ],
];
