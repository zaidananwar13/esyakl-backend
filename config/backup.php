<?php

/*
|--------------------------------------------------------------------------
| Database backup — `php artisan db:backup`
|--------------------------------------------------------------------------
|
| PostgreSQL (`pg_dump -Fc`) + streaming AES-256-GCM encryption
| (`BackupCipher`), stored on `BACKUP_DISK` with configurable retention.
|
*/

return [

    // Connection to dump; null = the app's default connection (pgsql).
    'connection' => env('BACKUP_DB_CONNECTION') ?: null,

    // Disk (config/filesystems.php) where backups are written.
    'disk' => env('BACKUP_DISK') ?: 'backups',

    // Folder inside the disk ('' = disk root).
    'directory' => trim((string) env('BACKUP_DIRECTORY', ''), '/'),

    // Backups older than this many days are deleted after each successful run.
    // 0 disables pruning.
    'retention_days' => is_numeric(env('BACKUP_RETENTION_DAYS'))
        ? (int) env('BACKUP_RETENTION_DAYS')
        : 30,

    // base64 of 32 random bytes (`openssl rand -base64 32`), optional "base64:" prefix.
    // Keep a copy outside the server — without it encrypted backups cannot be restored.
    'encryption_key' => env('BACKUP_ENCRYPTION_KEY') ?: null,

    'pg_dump' => [
        'binary' => env('BACKUP_PG_DUMP_PATH') ?: 'pg_dump',
        'timeout' => (int) (env('BACKUP_TIMEOUT') ?: 3600),
    ],

];
