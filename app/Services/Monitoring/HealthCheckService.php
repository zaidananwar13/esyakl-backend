<?php

namespace App\Services\Monitoring;

use App\Support\Monitoring\CheckResult;
use App\Support\Monitoring\Monitor;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

class HealthCheckService
{
    public const FAILED_LOGINS = 'failed_logins';

    /** @return list<CheckResult> */
    public function run(): array
    {
        $checks = [
            'database' => ['Database', fn () => $this->database()],
            'redis' => ['Redis', fn () => $this->redis()],
            'services' => ['Service server', fn () => $this->services()],
            'frontend' => ['Frontend (PM2)', fn () => $this->frontend()],
            'disk' => ['Disk', fn () => $this->disk()],
            'memory' => ['RAM', fn () => $this->memory()],
            'queue' => ['Antrean', fn () => $this->queue()],
            'failed_jobs' => ['Job gagal', fn () => $this->failedJobs()],
            'failed_logins' => ['Login gagal', fn () => $this->failedLogins()],
            'backup' => ['Backup database', fn () => $this->backup()],
        ];

        $results = [];

        foreach ($checks as $key => [$label, $check]) {
            $result = $this->guard($key, $label, $check);

            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    private function guard(string $key, string $label, Closure $check): ?CheckResult
    {
        try {
            return $check();
        } catch (Throwable $e) {
            return CheckResult::critical($key, $label, 'pemeriksaan gagal ('.class_basename($e).')');
        }
    }

    private function database(): CheckResult
    {
        try {
            DB::select('select 1');
        } catch (Throwable) {
            return CheckResult::critical('database', 'Database', 'PostgreSQL tidak bisa diakses');
        }

        return CheckResult::ok('database', 'Database', 'PostgreSQL terhubung');
    }

    private function redis(): ?CheckResult
    {
        $usesRedis = in_array('redis', [
            config('cache.default'),
            config('queue.default'),
            config('session.driver'),
        ], true);

        if (! $usesRedis) {
            return null;
        }

        try {
            Redis::connection()->ping();
        } catch (Throwable) {
            return CheckResult::critical('redis', 'Redis', 'tidak bisa diakses');
        }

        return CheckResult::ok('redis', 'Redis', 'terhubung');
    }

    private function services(): ?CheckResult
    {
        $services = (array) config('monitoring.services', []);

        if ($services === []) {
            return null;
        }

        $down = array_values(array_filter(
            $services,
            fn (string $service) => Process::timeout(10)->run(['systemctl', 'is-active', '--quiet', $service])->failed(),
        ));

        return $down === []
            ? CheckResult::ok('services', 'Service server', count($services).' service aktif')
            : CheckResult::critical('services', 'Service server', 'MATI: '.implode(', ', $down));
    }

    private function frontend(): ?CheckResult
    {
        $url = (string) config('monitoring.frontend_url', '');

        if ($url === '') {
            return null;
        }

        try {
            $response = Http::timeout(4)->connectTimeout(2)->get($url);

            return $response->status() < 500
                ? CheckResult::ok('frontend', 'Frontend (PM2)', 'merespons (HTTP '.$response->status().')')
                : CheckResult::critical('frontend', 'Frontend (PM2)', 'HTTP '.$response->status());
        } catch (Throwable) {
            return CheckResult::critical('frontend', 'Frontend (PM2)', 'tidak merespons di '.$url);
        }
    }

    private function disk(): ?CheckResult
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());

        if (! $total || $free === false) {
            return null;
        }

        $used = (int) round(100 * (1 - $free / $total));
        $message = "{$used} % terpakai (sisa ".Number::fileSize($free, precision: 1).')';

        return match (true) {
            $used >= (int) config('monitoring.thresholds.disk_critical') => CheckResult::critical('disk', 'Disk', $message),
            $used >= (int) config('monitoring.thresholds.disk_warning') => CheckResult::warning('disk', 'Disk', $message),
            default => CheckResult::ok('disk', 'Disk', $message),
        };
    }

    private function memory(): ?CheckResult
    {
        if (! is_readable('/proc/meminfo')) {
            return null;
        }

        preg_match('/^MemTotal:\s+(\d+)/m', (string) file_get_contents('/proc/meminfo'), $total);
        preg_match('/^MemAvailable:\s+(\d+)/m', (string) file_get_contents('/proc/meminfo'), $available);

        if (empty($total[1]) || ! isset($available[1])) {
            return null;
        }

        $used = (int) round(100 * (1 - (int) $available[1] / (int) $total[1]));
        $message = "{$used} % terpakai";

        return $used >= (int) config('monitoring.thresholds.memory_warning')
            ? CheckResult::warning('memory', 'RAM', $message)
            : CheckResult::ok('memory', 'RAM', $message);
    }

    private function queue(): ?CheckResult
    {
        if (config('queue.default') === 'sync') {
            return null;
        }

        $waiting = 0;

        foreach ((array) config('monitoring.queues', []) as $queue) {
            $waiting += Queue::size($queue);
        }

        return $waiting >= (int) config('monitoring.thresholds.queue_backlog')
            ? CheckResult::warning('queue', 'Antrean', "{$waiting} job menunggu — worker tertinggal atau mati")
            : CheckResult::ok('queue', 'Antrean', "{$waiting} job menunggu");
    }

    private function failedJobs(): ?CheckResult
    {
        if (config('queue.default') === 'sync' || ! Schema::hasTable('failed_jobs')) {
            return null;
        }

        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count();

        return $failed > 0
            ? CheckResult::warning('failed_jobs', 'Job gagal', "{$failed} job gagal dalam 1 jam terakhir")
            : CheckResult::ok('failed_jobs', 'Job gagal', 'tidak ada dalam 1 jam terakhir');
    }

    private function failedLogins(): CheckResult
    {
        $count = Monitor::countLastHours(self::FAILED_LOGINS, 2);

        return $count >= (int) config('monitoring.thresholds.failed_logins_per_hour')
            ? CheckResult::warning('failed_logins', 'Login gagal', "{$count} percobaan gagal dalam ±1 jam")
            : CheckResult::ok('failed_logins', 'Login gagal', "{$count} dalam ±1 jam");
    }

    private function backup(): ?CheckResult
    {
        if (! config('monitoring.check_backup')) {
            return null;
        }

        $latest = $this->latestBackup();

        if ($latest === null) {
            return CheckResult::critical('backup', 'Backup database', 'belum ada backup sama sekali');
        }

        [$time, $size] = $latest;
        $hours = (int) floor($time->diffInHours(now()));
        $message = 'terakhir '.$time->timezone('Asia/Jakarta')->format('d/m H:i').' WIB ('.Number::fileSize($size, precision: 1).')';

        return $hours >= (int) config('monitoring.thresholds.backup_max_age_hours')
            ? CheckResult::critical('backup', 'Backup database', "{$message} — sudah {$hours} jam, backup malam gagal?")
            : CheckResult::ok('backup', 'Backup database', $message);
    }

    /** @return array{0: Carbon, 1: int}|null */
    private function latestBackup(): ?array
    {
        $disk = Storage::disk((string) config('backup.disk'));
        $connection = config('backup.connection') ?: config('database.default');
        $prefix = config("database.connections.{$connection}.database").'_';

        $files = collect($disk->files((string) config('backup.directory')))
            ->filter(fn (string $path) => str_starts_with(basename($path), $prefix) && str_contains(basename($path), '.dump'))
            ->sort()
            ->values();

        if ($files->isEmpty()) {
            return null;
        }

        $path = $files->last();

        return [Carbon::createFromTimestamp($disk->lastModified($path)), $disk->size($path)];
    }
}
