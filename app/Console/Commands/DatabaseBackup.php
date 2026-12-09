<?php

namespace App\Console\Commands;

use App\Console\Commands\Support\BackupCipher;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Daily PostgreSQL backup: `pg_dump -Fc` -> AES-256-GCM (`BackupCipher`)
 * -> `BACKUP_DISK`, then prune backups older than `BACKUP_RETENTION_DAYS`.
 */
class DatabaseBackup extends Command
{
    protected $signature = 'db:backup';

    protected $description = 'Backup database PostgreSQL (pg_dump -Fc + enkripsi AES-256-GCM) ke disk backup, lalu hapus backup lama';

    public function handle(): int
    {
        $tempFiles = [];

        try {
            $connection = $this->connectionConfig();
            $cipher = $this->cipher();
            $diskName = (string) config('backup.disk');
            $disk = Storage::disk($diskName);

            $filename = sprintf(
                '%s_%s.dump%s',
                $connection['database'],
                now()->format('Y-m-d_His'),
                $cipher ? '.enc' : '',
            );

            $dumpFile = $tempFiles[] = $this->tempFile();

            $this->dump($connection, $dumpFile);

            $upload = $dumpFile;

            if ($cipher) {
                $upload = $tempFiles[] = $this->tempFile();
                $cipher->encryptFile($dumpFile, $upload);
            }

            $path = $this->store($disk, $upload, $filename);
            $size = filesize($upload);
        } catch (Throwable $e) {
            return $this->reportFailure('Database backup failed', $e);
        } finally {
            foreach ($tempFiles as $file) {
                @unlink($file);
            }
        }

        Log::info('Database backup stored', [
            'disk' => $diskName,
            'path' => $path,
            'bytes' => $size,
            'encrypted' => $cipher !== null,
        ]);
        $this->components->info(sprintf(
            'Backup tersimpan di disk [%s]: %s (%s)',
            $diskName, $path, Number::fileSize($size, precision: 1),
        ));

        try {
            $deleted = $this->prune($disk, $connection['database']);
        } catch (Throwable $e) {
            return $this->reportFailure('Database backup stored, but pruning old backups failed', $e);
        }

        if ($deleted !== []) {
            Log::info('Old database backups pruned', ['disk' => $diskName, 'deleted' => $deleted]);
            $this->components->info(sprintf(
                '%d backup lebih lama dari %d hari dihapus.',
                count($deleted), (int) config('backup.retention_days'),
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return array{name: string, host: string, port: string, database: string, username: string, password: string}
     */
    private function connectionConfig(): array
    {
        $name = config('backup.connection') ?: config('database.default');
        $config = config("database.connections.{$name}");

        if (! is_array($config)) {
            throw new RuntimeException("Koneksi database [{$name}] tidak ditemukan.");
        }

        $config = (new ConfigurationUrlParser)->parseConfiguration($config);

        if (($config['driver'] ?? null) !== 'pgsql') {
            throw new RuntimeException(sprintf(
                'db:backup hanya mendukung PostgreSQL (pgsql); koneksi [%s] memakai driver [%s].',
                $name, $config['driver'] ?? '?',
            ));
        }

        if (blank($config['database'] ?? null)) {
            throw new RuntimeException("Nama database untuk koneksi [{$name}] kosong.");
        }

        $host = $config['write']['host'] ?? $config['host'] ?? '127.0.0.1';

        return [
            'name' => (string) $name,
            'host' => (string) Arr::first(Arr::wrap($host)),
            'port' => (string) ($config['write']['port'] ?? $config['port'] ?? '5432'),
            'database' => (string) $config['database'],
            'username' => (string) ($config['write']['username'] ?? $config['username'] ?? ''),
            'password' => (string) ($config['write']['password'] ?? $config['password'] ?? ''),
        ];
    }

    private function cipher(): ?BackupCipher
    {
        $key = (string) config('backup.encryption_key');

        if ($key === '') {
            Log::warning('BACKUP_ENCRYPTION_KEY is empty — database backup is stored UNENCRYPTED.');
            $this->components->warn('BACKUP_ENCRYPTION_KEY kosong — backup disimpan TANPA enkripsi.');

            return null;
        }

        return BackupCipher::fromKey($key);
    }

    /** @param array<string, string> $connection */
    private function dump(array $connection, string $dumpFile): void
    {
        $binary = (string) config('backup.pg_dump.binary', 'pg_dump');

        $command = [
            $binary,
            '--format=custom',
            '--compress=6',
            '--no-owner',
            '--no-privileges',
            '--host='.$connection['host'],
            '--port='.$connection['port'],
            '--username='.$connection['username'],
            '--file='.$dumpFile,
            $connection['database'],
        ];

        $env = $connection['password'] !== '' ? ['PGPASSWORD' => $connection['password']] : [];

        $result = Process::timeout((int) config('backup.pg_dump.timeout', 3600))
            ->env($env)
            ->run($command);

        if ($result->failed()) {
            throw new RuntimeException(sprintf(
                'pg_dump gagal (exit code %s): %s',
                $result->exitCode() ?? '?',
                Str::limit(trim($result->errorOutput() ?: $result->output()), 1000) ?: 'tanpa pesan error',
            ));
        }

        clearstatcache(true, $dumpFile);

        if (! is_file($dumpFile) || filesize($dumpFile) < 5) {
            throw new RuntimeException('pg_dump selesai tanpa error tetapi hasil dump kosong.');
        }

        $handle = fopen($dumpFile, 'rb');
        $magic = $handle ? fread($handle, 5) : '';
        if (is_resource($handle)) {
            fclose($handle);
        }

        if ($magic !== 'PGDMP') {
            throw new RuntimeException('Hasil dump tidak valid (header PGDMP tidak ditemukan).');
        }
    }

    private function store(Filesystem $disk, string $file, string $filename): string
    {
        $directory = (string) config('backup.directory');
        $path = ltrim($directory.'/'.$filename, '/');
        $stream = fopen($file, 'rb');

        try {
            $written = $disk->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($written === false || $disk->size($path) !== filesize($file)) {
            throw new RuntimeException('Backup gagal disimpan utuh ke disk ['.config('backup.disk')."]: {$path}");
        }

        return $path;
    }

    /** @return list<string> */
    private function prune(Filesystem $disk, string $database): array
    {
        $retention = (int) config('backup.retention_days');

        if ($retention <= 0) {
            return [];
        }

        $cutoff = now()->subDays($retention);
        $pattern = '/^'.preg_quote($database, '/').'_(\d{4}-\d{2}-\d{2}_\d{6})\.(?:dump|sql\.gz)(?:\.enc)?$/';
        $deleted = [];

        foreach ($disk->files((string) config('backup.directory')) as $file) {
            if (! preg_match($pattern, basename($file), $match)) {
                continue;
            }

            try {
                $takenAt = Carbon::createFromFormat('Y-m-d_His', $match[1]);
            } catch (Throwable) {
                continue;
            }

            if ($takenAt instanceof Carbon && $takenAt->lt($cutoff)) {
                $disk->delete($file);
                $deleted[] = $file;
            }
        }

        return $deleted;
    }

    private function tempFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'esbk');

        if ($path === false) {
            throw new RuntimeException('Tidak bisa membuat file sementara di '.sys_get_temp_dir());
        }

        return $path;
    }

    private function reportFailure(string $message, Throwable $e): int
    {
        Log::error($message.': '.$e->getMessage(), ['exception' => $e]);
        $this->components->error('Backup database GAGAL: '.$e->getMessage());

        return self::FAILURE;
    }
}
