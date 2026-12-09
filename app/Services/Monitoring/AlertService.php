<?php

namespace App\Services\Monitoring;

use App\Support\Monitoring\CheckResult;
use App\Support\Monitoring\ExceptionReporter;
use App\Support\Monitoring\Monitor;
use Illuminate\Support\Carbon;

class AlertService
{
    /** @param list<CheckResult> $results */
    public function process(array $results): void
    {
        if (! Monitor::telegramEnabled()) {
            return;
        }

        $store = Monitor::store();
        $now = now()->getTimestamp();

        foreach ($results as $result) {
            $key = "monitor:alert:{$result->key}";
            /** @var array{level: string, since: int, sent_at: int}|null $state */
            $state = $store->get($key);

            if ($result->isOk()) {
                if ($state !== null) {
                    Monitor::send("✅ Pulih — {$result->label}: {$result->message}\nGangguan sejak ".$this->clock($state['since']).' ('.$this->duration($now - $state['since']).').');
                    $store->forget($key);
                }

                continue;
            }

            $escalated = $state !== null && $state['level'] === CheckResult::WARNING && $result->level === CheckResult::CRITICAL;
            $due = $state === null || $now - $state['sent_at'] >= (int) config('monitoring.repeat_minutes', 60) * 60;

            if (! $due && ! $escalated) {
                continue;
            }

            $since = $state['since'] ?? $now;
            $text = $result->line().($state !== null ? "\nMasih terjadi sejak ".$this->clock($since).' ('.$this->duration($now - $since).').' : '');
            $sent = Monitor::send($text);

            $store->forever($key, [
                'level' => $result->level,
                'since' => $since,
                'sent_at' => $sent ? $now : ($state['sent_at'] ?? 0),
            ]);
        }
    }

    /** @param list<CheckResult> $results */
    public function sendDigest(array $results): bool
    {
        $problems = array_values(array_filter($results, fn (CheckResult $result) => ! $result->isOk()));

        $lines = ['☀️ Ringkasan harian · '.now()->timezone('Asia/Jakarta')->translatedFormat('l, d F Y')];
        $lines[] = $problems === [] ? 'Status: ✅ semua sehat' : 'Status: ⚠️ '.count($problems).' masalah';
        $lines[] = '';

        foreach ($results as $result) {
            $lines[] = $result->line();
        }

        $lines[] = '';
        $lines[] = '24 jam terakhir:';
        $lines[] = '· Login gagal: '.Monitor::countLastHours(HealthCheckService::FAILED_LOGINS, 24);
        $lines[] = '· Error aplikasi: '.Monitor::countLastHours(ExceptionReporter::COUNTER, 24);

        return Monitor::send(implode("\n", $lines));
    }

    private function clock(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, 'Asia/Jakarta')->format('d/m H:i').' WIB';
    }

    private function duration(int $seconds): string
    {
        $minutes = intdiv(max($seconds, 0), 60);

        return $minutes < 60
            ? "{$minutes} menit"
            : intdiv($minutes, 60).' jam '.($minutes % 60).' menit';
    }
}
