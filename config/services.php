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

    'lcegateway' => [
        'username'      => env('LC_GATEWAY_USERNAME'),
        'password'      => env('LC_GATEWAY_PASSWORD'),
        'portal_server' => env('LC_GATEWAY_PORTAL_SERVER'),
        'hmac_user'     => env('LC_GATEWAY_HMAC_USER'),
        'hmac_key'      => env('LC_GATEWAY_HMAC_KEY'),
    ],

    'auth_server' => [
        'base_url'    => env('AUTH_SERVER_BASE_URL', 'http://auth-service.local'),
        'verify_path' => env('AUTH_SERVER_VERIFY_PATH', '/api/v1/auth/token-verify'),
        'service_name' => env('AUTH_SERVER_SERVICE_NAME', 'my-service'),
        'call_token'  => env('AUTH_SERVER_CALL_TOKEN', ''),

        'timeout'  => (int) env('AUTH_SERVER_TIMEOUT', 3),
        'retries'  => (int) env('AUTH_SERVER_RETRIES', 1),
        'retry_ms' => (int) env('AUTH_SERVER_RETRY_MS', 100),

        // Redis caching on client side
        'cache_ttl' => (int) env('AUTH_SERVER_CACHE_TTL', 30),
    ],

    'old_api' => [
        'base_url' => env('OLD_API_BASE_URL', 'http://localhost'),
        'api_key' => env('OLD_API_KEY'),
    ],

    'x_secret_key' => env('X_SECRET_KEY'),

    // Report builder: each service's API base (with its /api prefix) that serves
    // GET /report-datasets. Empty = not asked. Data asks itself over loopback.
    'report_datasets' => [
        'urls' => [
            'data' => env('REPORTS_DATA_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api'),
            'operations' => env('REPORTS_OPERATIONS_URL'),
            'toolbox' => env('REPORTS_TOOLBOX_URL'),
            'hiring' => env('REPORTS_HIRING_URL'),
            'inventory' => env('REPORTS_INVENTORY_URL'),
            'maintenance' => env('REPORTS_MAINTENANCE_URL'),
            'screens' => env('REPORTS_SCREENS_URL'),
            'audit' => env('REPORTS_AUDIT_URL'),
        ],
        // Seconds for a whole preview (every dataset query and retry together) and per catalog call.
        'preview_timeout' => (int) env('REPORTS_PREVIEW_TIMEOUT', 15),
        // A full run has no total timeout: it fails only when a service streaming its rows
        // sends nothing at all for this many seconds.
        'read_timeout' => (int) env('REPORTS_READ_TIMEOUT', 300),
        'catalog_timeout' => (int) env('REPORTS_CATALOG_TIMEOUT', 5),
        // The dashboard's base URL, without a locale: the links in a scheduled report's notification and
        // email. A scheduled run fails while it is empty.
        'dashboard_url' => env('REPORTS_DASHBOARD_URL'),
    ],

    // Perfect Day: OperationsPizza shift and clock-out feeds (shared secret).
    'operations' => [
        'base_url' => env('OPERATIONS_API_URL'),
        'secret_key' => env('OPERATIONS_SECRET_KEY'),
    ],

    // Store score: HiringPizza's weekly final labor (shared secret).
    'hiring' => [
        'base_url' => env('HIRING_API_URL'),
        'secret_key' => env('HIRING_SECRET_KEY'),
    ],

    // KPI: ScreensPizza's daily totals, for who worked where (shared secret).
    'screens' => [
        'base_url' => env('SCREENS_API_URL'),
        'secret_key' => env('SCREENS_SECRET_KEY'),
    ],

    // The old forms system ("hooks"): read once by tasks:import-money-owed.
    'hooks' => [
        'base_url' => env('HOOKS_API_URL'),
        'secret_key' => env('HOOKS_API_URL_HEADER_KEY'),
    ],
];
