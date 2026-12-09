<?php

namespace App\Console\Commands;

use App\Services\Monitoring\AlertService;
use App\Services\Monitoring\HealthCheckService;
use App\Support\Monitoring\CheckResult;
use App\Support\Monitoring\ExceptionReporter;
use App\Support\Monitoring\Monitor;
use Illuminate\Console\Command;

class MonitorHealthCheck extends Command
{
    protected $signature = 'esyakl:health-check
        {--digest : Kirim ringkasan harian ke Telegram}
        {--test : Kirim satu pesan uji ke Telegram}';

    protected $description = 'Periksa kesehatan server & aplikasi, kirim alarm ke Telegram';

    public function handle(HealthCheckService $health, AlertService $alerts, ExceptionReporter $exceptions): int
    {
        if ($this->option('test')) {
            return $this->sendTest();
        }

        $results = $health->run();

        $this->table(
            ['Cek', 'Status', 'Keterangan'],
            array_map(fn (CheckResult $result) => [$result->label, $result->icon(), $result->message], $results),
        );

        if (! Monitor::telegramEnabled()) {
            $this->components->warn('Telegram belum diatur (MONITOR_TELEGRAM_BOT_TOKEN / MONITOR_TELEGRAM_CHAT_ID) — alarm tidak dikirim.');

            return self::SUCCESS;
        }

        if ($this->option('digest')) {
            $alerts->sendDigest($results)
                ? $this->components->info('Ringkasan harian terkirim.')
                : $this->components->error('Ringkasan harian GAGAL terkirim.');

            return self::SUCCESS;
        }

        $alerts->process($results);
        $exceptions->flush();

        return self::SUCCESS;
    }

    private function sendTest(): int
    {
        if (! Monitor::telegramEnabled()) {
            $this->components->error('Isi MONITOR_TELEGRAM_BOT_TOKEN dan MONITOR_TELEGRAM_CHAT_ID di .env, lalu php artisan optimize.');

            return self::FAILURE;
        }

        if (! Monitor::send('🔔 Tes alarm E-Syakl — kalau pesan ini sampai, jalur alarm sudah benar.')) {
            $this->components->error('Gagal terkirim. Cek token bot, chat id, dan bahwa kamu sudah mengirim pesan ke bot lebih dulu.');

            return self::FAILURE;
        }

        $this->components->info('Pesan uji terkirim — cek Telegram.');

        return self::SUCCESS;
    }
}
