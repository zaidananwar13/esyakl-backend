<?php

namespace App\Support\Monitoring;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends reported exceptions directly to Telegram (inline, scrubbed, deduplicated).
 * Never sends request bodies, cookies, headers, SQL bindings, emails, or phone numbers.
 */
class ExceptionReporter
{
    public const COUNTER = 'exceptions';

    private const INDEX = 'monitor:exception-index';

    private const MAX_MESSAGE = 300;

    public function report(Throwable $e): void
    {
        if (! Monitor::telegramEnabled()) {
            return;
        }

        try {
            Monitor::bump(self::COUNTER);

            [$file, $line] = $this->origin($e);
            $fingerprint = sha1(get_class($e).'|'.$file.'|'.$line);
            $key = "monitor:exception:{$fingerprint}";
            $store = Monitor::store();
            $state = $store->get($key);

            if ($state !== null) {
                $state['repeats']++;
                $store->put($key, $state, now()->addDay());

                return;
            }

            $store->put($key, [
                'class' => class_basename($e),
                'where' => "{$file}:{$line}",
                'window_start' => now()->getTimestamp(),
                'repeats' => 0,
            ], now()->addDay());
            $store->forever(self::INDEX, array_values(array_unique([...(array) $store->get(self::INDEX, []), $fingerprint])));

            Monitor::send($this->message($e, $file, $line));
        } catch (Throwable) {
            // Reporting must never become an error of its own.
        }
    }

    public function flush(): void
    {
        if (! Monitor::telegramEnabled()) {
            return;
        }

        $store = Monitor::store();
        $window = (int) config('monitoring.exception_window_minutes', 60) * 60;
        $now = now()->getTimestamp();
        $keep = [];

        foreach ((array) $store->get(self::INDEX, []) as $fingerprint) {
            $key = "monitor:exception:{$fingerprint}";
            $state = $store->get($key);

            if ($state === null) {
                continue;
            }

            if ($now - $state['window_start'] < $window) {
                $keep[] = $fingerprint;

                continue;
            }

            if ($state['repeats'] === 0) {
                $store->forget($key);

                continue;
            }

            Monitor::send("↻ {$state['class']} di {$state['where']} terjadi lagi {$state['repeats']}× dalam ".intdiv($window, 60).' menit terakhir.');
            $store->put($key, [...$state, 'window_start' => $now, 'repeats' => 0], now()->addDay());
            $keep[] = $fingerprint;
        }

        $store->forever(self::INDEX, $keep);
    }

    private function message(Throwable $e, string $file, int $line): string
    {
        $lines = [
            '🟡 Error aplikasi',
            class_basename($e).': '.$this->scrub($e),
            "Di: {$file}:{$line}",
            $this->context(),
            'Waktu: '.Carbon::now('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB',
            'Detail lengkap: storage/logs/laravel.log',
        ];

        return implode("\n", array_filter($lines));
    }

    private function scrub(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $info = $e->errorInfo ?? [];

            return 'query database gagal (SQLSTATE '.($info[0] ?? '?').', kode '.($info[1] ?? '?').')';
        }

        $message = $e->getMessage();
        $message = (string) preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/', '[email]', $message);
        $message = (string) preg_replace('/\+?\d[\d\s.-]{7,}\d/', '[angka]', $message);
        $message = (string) preg_replace('/\?\S+/', '?…', $message);

        return $message === '' ? '(tanpa pesan)' : Str::limit($message, self::MAX_MESSAGE);
    }

    /** @return array{0: string, 1: int} */
    private function origin(Throwable $e): array
    {
        $candidates = [['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()];

        foreach ($candidates as $frame) {
            $relative = $this->relative((string) ($frame['file'] ?? ''));

            if ($relative !== '' && ! str_starts_with($relative, 'vendor/')) {
                return [$relative, (int) ($frame['line'] ?? 0)];
            }
        }

        return [$this->relative($e->getFile()), $e->getLine()];
    }

    private function relative(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $base = str_replace('\\', '/', base_path()).'/';

        return Str::startsWith($path, $base) ? Str::after($path, $base) : $path;
    }

    private function context(): string
    {
        try {
            $request = request();

            if ($request->route() === null) {
                return 'Konteks: perintah artisan / antrean / scheduler';
            }

            $route = $request->route()->getName() ?? '-';
            $lines = ["Endpoint: {$request->method()} {$route} (/".ltrim($request->path(), '/').')'];

            if (Auth::hasUser()) {
                $user = Auth::user();
                $lines[] = 'User: #'.$user->getAuthIdentifier();
            } else {
                $lines[] = 'User: tamu';
            }

            return implode("\n", $lines);
        } catch (Throwable) {
            return 'Konteks: (tidak terbaca)';
        }
    }
}
