<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'allowed_user_id' => env('TELEGRAM_ALLOWED_USER_ID'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'mode' => env('TELEGRAM_MODE', 'polling'),
        'webhook_url' => env('TELEGRAM_WEBHOOK_URL'),
    ],
    'google' => [
        // Solo desde .env del servidor; nunca en el repositorio.
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env(
            'GOOGLE_REDIRECT_URI',
            'http://localhost:8000/integrations/google/callback'
        ),
        // Permiso mínimo: solo archivos creados por la aplicación.
        'scope' => 'https://www.googleapis.com/auth/drive.file',
    ],
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-5-mini'),
        'transcription_model' => env(
            'OPENAI_TRANSCRIPTION_MODEL',
            'gpt-4o-mini-transcribe'
        ),
        'timeout' => (int) env('OPENAI_TIMEOUT', 60),
    ],

];
