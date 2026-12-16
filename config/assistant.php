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

    // Memoria persistente (etapa 2). Todo se guarda en MySQL; no hay
    // base vectorial ni servicios externos.
    'memory' => [
        'enabled' => (bool) env('ASSISTANT_MEMORY_ENABLED', true),

        // Ventana de conversación que se envía a la IA en cada mensaje.
        'window_messages' => (int) env(
            'ASSISTANT_MEMORY_WINDOW_MESSAGES',
            12
        ),
        'window_hours' => (int) env(
            'ASSISTANT_MEMORY_WINDOW_HOURS',
            24
        ),

        // Resumen persistente de lo que sale de la ventana.
        'summary_enabled' => (bool) env(
            'ASSISTANT_MEMORY_SUMMARY_ENABLED',
            true
        ),
        // Mensajes fuera de la ventana necesarios para resumir
        // (evita llamar a la IA por cada mensaje).
        'summary_min_messages' => (int) env(
            'ASSISTANT_MEMORY_SUMMARY_MIN_MESSAGES',
            8
        ),
        // Texto máximo que se manda a resumir en una sola llamada.
        'summary_chunk_chars' => (int) env(
            'ASSISTANT_MEMORY_SUMMARY_CHUNK_CHARS',
            6000
        ),
        'summary_max_chars' => (int) env(
            'ASSISTANT_MEMORY_SUMMARY_MAX_CHARS',
            1500
        ),

        // Tope de tokens (estimados) de TODO el contexto de memoria
        // que se agrega a cada mensaje: resumen + recuerdos + historial
        // técnico.
        'context_max_tokens' => (int) env(
            'ASSISTANT_MEMORY_CONTEXT_MAX_TOKENS',
            700
        ),

        'recall_max_items' => (int) env(
            'ASSISTANT_MEMORY_RECALL_MAX_ITEMS',
            8
        ),
        'content_max_chars' => (int) env(
            'ASSISTANT_MEMORY_CONTENT_MAX_CHARS',
            600
        ),
        // Similitud (0 a 1) a partir de la cual dos recuerdos se
        // consideran casi iguales.
        'similarity_threshold' => (float) env(
            'ASSISTANT_MEMORY_SIMILARITY',
            0.8
        ),
        'max_active_per_user' => (int) env(
            'ASSISTANT_MEMORY_MAX_ACTIVE',
            2000
        ),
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


    // Almacenamiento en Google Drive (etapa 3A). Permiso drive.file.
    'drive' => [
        'enabled' => (bool) env('ASSISTANT_DRIVE_ENABLED', true),
        'root_folder' => env('ASSISTANT_DRIVE_ROOT_FOLDER', 'Dayana Assistant'),
        'general_project_folder' => 'General',

        'categories' => [
            'gastos',
            'bitacoras',
            'evidencias',
            'reportes',
            'fotografias',
            'documentos',
        ],

        // Tamaño máximo por archivo (MB).
        'max_mb' => (int) env('ASSISTANT_DRIVE_MAX_MB', 20),

        // Extensión => tipos MIME aceptados (se compara contra el contenido).
        'allowed_types' => [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'heic' => ['image/heic', 'image/heif'],
            'pdf' => ['application/pdf'],
            'txt' => ['text/plain'],
            'csv' => ['text/csv', 'text/plain', 'application/csv'],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
            ],
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
            ],
        ],

        'timeout' => (int) env('ASSISTANT_DRIVE_TIMEOUT', 60),
        'connect_timeout' => 10,
        'retries' => (int) env('ASSISTANT_DRIVE_RETRIES', 3),
        // Milisegundos de espera base entre reintentos (se duplica).
        'retry_ms' => (int) env('ASSISTANT_DRIVE_RETRY_MS', 500),

        // Enviar aviso por correo de Google al compartir en lectura.
        'notify_on_share' => (bool) env('ASSISTANT_DRIVE_NOTIFY_SHARE', false),
    ],


    // Gastos (etapa 3B): comprobantes por Telegram, OCR con IA y confirmación.
    'expenses' => [
        'enabled' => (bool) env('ASSISTANT_EXPENSES_ENABLED', true),
        'ocr_enabled' => (bool) env('ASSISTANT_EXPENSES_OCR_ENABLED', true),

        // Área por defecto si no se ha elegido con /gastoarea.
        'default_workspace' => env('ASSISTANT_EXPENSES_DEFAULT_WORKSPACE', 'personal'),
        'no_trip_folder' => 'Sin viaje',

        // Moneda que se propone si el ticket solo muestra "$" (el usuario la ve y puede corregirla).
        'default_currency' => env('ASSISTANT_EXPENSES_DEFAULT_CURRENCY', 'MXN'),
        'currencies' => ['MXN', 'USD', 'EUR', 'CAD', 'GBP'],

        'categories' => [
            'combustible', 'alimentos', 'hospedaje', 'transporte', 'casetas',
            'material', 'herramienta', 'servicios', 'papeleria', 'otros',
        ],

        // Tamaño máximo de imagen/PDF que se envía a la IA (MB).
        // Convertir HEIC a JPEG (temporal, solo para leerlo) si hay Imagick con HEIC.
        'heic_convert' => (bool) env('ASSISTANT_EXPENSES_HEIC_CONVERT', true),

        'ocr_max_mb' => (int) env('ASSISTANT_EXPENSES_OCR_MAX_MB', 15),

        // Estimación CONSERVADORA de tokens de entrada cuando OpenAI no puede
        // contarlos (no se usa el tamaño en base64).
        'image_token_estimate' => (int) env('ASSISTANT_EXPENSES_IMAGE_TOKENS', 2500),
        'pdf_token_estimate' => (int) env('ASSISTANT_EXPENSES_PDF_TOKENS', 6000),

        // Avisos (no bloqueos) al confirmar.
        'future_days_warn' => 1,
        'past_days_warn' => 400,
        'max_amount' => '9999999.99',
    ],

];
