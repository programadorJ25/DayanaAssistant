<?php

return [
    'name' => env('ASSISTANT_NAME', 'Dayana'),

    'version' => env('ASSISTANT_VERSION', '0.1.0'),

    'timezone' => env(
        'ASSISTANT_TIMEZONE',
        'America/Mexico_City'
    ),

    'morning_summary_enabled' => env(
        'ASSISTANT_MORNING_SUMMARY_ENABLED',
        true
    ),

    'evening_summary_enabled' => env(
        'ASSISTANT_EVENING_SUMMARY_ENABLED',
        true
    ),

    'reminders_enabled' => env(
        'ASSISTANT_REMINDERS_ENABLED',
        true
    ),

    'ai' => [
        'enabled' => env('AI_ENABLED', true),

        'monthly_budget_usd' => (float) env(
            'AI_MONTHLY_BUDGET_USD',
            5.00
        ),

        'daily_budget_usd' => (float) env(
            'AI_DAILY_BUDGET_USD',
            0.50
        ),

        'max_output_tokens' => (int) env(
            'AI_MAX_OUTPUT_TOKENS',
            2000
        ),

        'saving_output_tokens' => (int) env(
            'AI_SAVING_OUTPUT_TOKENS',
            800
        ),

        'budget_timezone' => env(
            'AI_BUDGET_TIMEZONE',
            'America/Mexico_City'
        ),

        'alerts_enabled' => env(
            'AI_BUDGET_ALERTS_ENABLED',
            true
        ),

        // USD por cada millón de tokens.
        'pricing' => [
            'gpt-5-mini' => [
                'input' => 0.25,
                'cached_input' => 0.025,
                'output' => 2.00,
            ],

            'gpt-5-mini-2025-08-07' => [
                'input' => 0.25,
                'cached_input' => 0.025,
                'output' => 2.00,
            ],
        ],
    ],

    'health' => [
        // Almacén de caché para el estado de las alertas. Debe
        // funcionar sin MySQL (por eso "file" y no "database").
        'state_store' => env('ASSISTANT_HEALTH_STATE_STORE', 'file'),

        // Archivo que pausa vigilante y alertas durante mantenimiento.
        'maintenance_flag' => env(
            'ASSISTANT_MAINTENANCE_FLAG',
            storage_path('framework/dayana.maintenance')
        ),

        // El latido del worker se emite cada 5 minutos.
        'worker_heartbeat_max_age_minutes' => (int) env(
            'ASSISTANT_HEALTH_WORKER_MAX_AGE',
            15
        ),

        // El listener renueva su latido en cada ciclo de ~20 s.
        'listener_heartbeat_max_age_minutes' => (int) env(
            'ASSISTANT_HEALTH_LISTENER_MAX_AGE',
            3
        ),

        // Antigüedad máxima de jobs o updates sin atender.
        'backlog_max_age_minutes' => (int) env(
            'ASSISTANT_HEALTH_BACKLOG_MAX_AGE',
            15
        ),

        'failed_jobs_warn_threshold' => (int) env(
            'ASSISTANT_HEALTH_FAILED_JOBS_WARN',
            1
        ),

        // Tiempo mínimo entre alertas del mismo problema.
        'alert_cooldown_minutes' => (int) env(
            'ASSISTANT_HEALTH_ALERT_COOLDOWN',
            60
        ),

        // URL de monitor externo (dead-man's switch). Opcional.
        'ping_url' => env('ASSISTANT_HEALTH_PING_URL'),
    ],

];
