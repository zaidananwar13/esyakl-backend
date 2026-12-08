<?php

return [
    /*
    |--------------------------------------------------------------------------
    | API Settings
    |--------------------------------------------------------------------------
    */
    'api' => [
        'title_prefix' => env('API_TITLE_PREFIX', 'E - Syakl'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Frontend URL Configuration
    |--------------------------------------------------------------------------
    | Used for OAuth redirects and email links.
    */
    'frontend_url' => env('FRONTEND_URL', 'https://arabic-go.com'),

    /*
    |--------------------------------------------------------------------------
    | Trusted Hosts
    |--------------------------------------------------------------------------
    | Comma-separated regex patterns for TrustHosts middleware.
    */
    'trusted_hosts' => array_values(array_filter(
        array_map('trim', explode(',', (string) (env('TRUSTED_HOSTS') ?: '^api\.arabic-go\.com$'))),
        static fn (string $pattern): bool => $pattern !== ''
    )),

    /*
    |--------------------------------------------------------------------------
    | Google OAuth redirect mode
    |--------------------------------------------------------------------------
    | true  (default): legacy flow the current frontend understands. The callback
    |       redirects to /student/my-class?api_token=...&name=...&email=...&img=...
    | false: secure flow. Redirects with ?code=<one-time code>; the frontend must
    |       exchange it via POST /auth/exchange. Switch only after the frontend
    |       supports it.
    */
    'oauth' => [
        'legacy_redirect' => (bool) env('OAUTH_LEGACY_REDIRECT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Settings
    |--------------------------------------------------------------------------
    */
    'password' => [
        'min_length' => 8,
        'require_uppercase' => true,
        'require_lowercase' => true,
        'require_number' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Reset Settings
    |--------------------------------------------------------------------------
    */
    'password_reset' => [
        'expiry_minutes' => env('PASSWORD_RESET_EXPIRY', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Verification Settings
    |--------------------------------------------------------------------------
    */
    'verification' => [
        'token_expiry_minutes' => env('VERIFICATION_TOKEN_EXPIRY', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Auth Cookie Settings
    |--------------------------------------------------------------------------
    */
    'auth_cookie' => [
        'secure' => filter_var(env('AUTH_COOKIE_SECURE', true), FILTER_VALIDATE_BOOL),
        'minutes' => (int) env('AUTH_COOKIE_MINUTES', 43200),
    ],

    /*
    |--------------------------------------------------------------------------
    | Class/Course Settings
    |--------------------------------------------------------------------------
    */
    'class' => [
        'default_expiry_days' => env('CLASS_DEFAULT_EXPIRY_DAYS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Quiz/Grading Settings
    |--------------------------------------------------------------------------
    */
    'grading' => [
        'pass_score' => env('QUIZ_PASS_SCORE', 78),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media & Assets Settings
    |--------------------------------------------------------------------------
    */
    'media' => [
        'base_url' => env('MEDIA_BASE_URL', 'https://admin.arabic-go.com/'),
        'upload_path' => 'uploads/media/',
    ],

    'storage' => [
        'base_url' => env('STORAGE_BASE_URL', 'https://api.arabic-go.com/storage/'),
    ],

    'certificate' => [
        'validity_years' => 2,
        'upload_path' => 'uploads/certificate/',
    ],

    'frontend' => [
        'base_url' => env('FRONTEND_URL', 'https://arabic-go.com/'),
        'local_url' => env('FRONTEND_LOCAL_URL', 'http://localhost:3000/'),
    ],

    /*
    |--------------------------------------------------------------------------
    | File Upload Settings
    |--------------------------------------------------------------------------
    */
    'uploads' => [
        'profile_image' => [
            'max_size' => 2 * 1024 * 1024, // 2MB
            'allowed_mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
        ],
        'project_file' => [
            'max_size' => 12 * 1024 * 1024, // 12MB
            'allowed_mimes' => [
                'application/zip',
                'application/x-rar-compressed',
                'application/pdf',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'text/plain',
            ],
            'allowed_extensions' => ['zip', 'rar', 'pdf', 'docx', 'txt'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Security Settings
    |--------------------------------------------------------------------------
    */
    'security' => [
        // Rate limiting
        'rate_limits' => [
            'login' => ['attempts' => 5, 'decay_minutes' => 1],
            'registration' => ['attempts' => 3, 'decay_minutes' => 1],
            'password_reset' => ['attempts' => 3, 'decay_minutes' => 5],
            'api_default' => ['attempts' => 60, 'decay_minutes' => 1],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance Settings
    |--------------------------------------------------------------------------
    */
    'performance' => [
        // CheckApiToken records a user_log "activity" row (status=false) for every
        // authenticated request. Only the newest activity row is ever read (today_spent),
        // so one row per user per window is enough. 0 = record on every request (old behaviour).
        'activity_log_throttle_seconds' => (int) env('ACTIVITY_LOG_THROTTLE_SECONDS', 60),

        // Short-lived cache for public, non-critical landing page data (overview-1..5).
        // The admin panel edits these tables directly, so changes show up after at most this long.
        // 0 disables caching.
        'public_cache_seconds' => (int) env('PUBLIC_CACHE_SECONDS', 120),

        // Render the certificate PDF after the HTTP response of "class/complete" is sent.
        'defer_certificate_pdf' => (bool) env('DEFER_CERTIFICATE_PDF', true),
    ],
];
