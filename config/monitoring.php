<?php

/*
|--------------------------------------------------------------------------
| Monitoring & alerts
|--------------------------------------------------------------------------
|
| Inner layer: `php artisan esyakl:health-check` (every 5 min) sends
| problems, "✅ Pulih", and an 08:00 WIB daily digest to Telegram;
| reported exceptions go to the same chat (`ExceptionReporter`).
| Outer layer: Healthchecks.io pings — alert when pings STOP.
|
| Everything is off while MONITOR_TELEGRAM_* values are empty (local/tests).
|
*/

return [

    'server_name' => env('MONITOR_SERVER_NAME', 'esyakl-prod'),

    'telegram' => [
        'bot_token' => env('MONITOR_TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('MONITOR_TELEGRAM_CHAT_ID'),
        'timeout' => 4,
    ],

    'healthchecks' => [
        'scheduler' => env('MONITOR_HC_SCHEDULER_URL'),
        'db_backup' => env('MONITOR_HC_DB_BACKUP_URL'),
    ],

    // `file` store keeps monitoring functional even when Redis/DB is down.
    'cache_store' => env('MONITOR_CACHE_STORE', 'file'),

    'repeat_minutes' => 60,

    'exception_window_minutes' => 60,

    // Comma-separated systemd units (e.g. nginx,php8.4-fpm,php8.1-fpm,postgresql@14-main).
    // Empty = skip systemd checks (local Windows/Laragon).
    'services' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MONITOR_SERVICES', '')),
    ))),

    // Optional local HTTP URL for PM2 frontend check (e.g. http://127.0.0.1:3000/).
    'frontend_url' => env('MONITOR_FRONTEND_URL'),

    'queues' => ['default'],

    'check_backup' => (bool) env('MONITOR_CHECK_BACKUP', false),

    'thresholds' => [
        'disk_warning' => 80,
        'disk_critical' => 90,
        'memory_warning' => 90,
        'queue_backlog' => 100,
        'failed_logins_per_hour' => 30,
        'backup_max_age_hours' => 26,
    ],

];
