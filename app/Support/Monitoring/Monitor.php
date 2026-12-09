<?php

namespace App\Support\Monitoring;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class Monitor
{
    private const MAX_MESSAGE = 3900;

    public static function telegramEnabled(): bool
    {
        return filled(config('monitoring.telegram.bot_token'))
            && filled(config('monitoring.telegram.chat_id'));
    }

    public static function send(string $text): bool
    {
        if (! self::telegramEnabled()) {
            return false;
        }

        $body = '['.config('monitoring.server_name').'] '.$text;

        try {
            return Http::timeout((int) config('monitoring.telegram.timeout', 4))
                ->connectTimeout(3)
                ->asForm()
                ->post('https://api.telegram.org/bot'.config('monitoring.telegram.bot_token').'/sendMessage', [
                    'chat_id' => (string) config('monitoring.telegram.chat_id'),
                    'text' => Str::limit($body, self::MAX_MESSAGE),
                    'disable_web_page_preview' => 'true',
                ])
                ->successful();
        } catch (Throwable) {
            return false;
        }
    }

    public static function store(): Repository
    {
        return Cache::store((string) config('monitoring.cache_store', 'file'));
    }

    public static function bump(string $counter): void
    {
        try {
            $key = self::hourKey($counter, now()->format('YmdH'));
            self::store()->add($key, 0, now()->addHours(26));
            self::store()->increment($key);
        } catch (Throwable) {
            // Never fail app requests because of monitoring counters.
        }
    }

    public static function countLastHours(string $counter, int $hours): int
    {
        $total = 0;

        for ($i = 0; $i < $hours; $i++) {
            $total += (int) self::store()->get(self::hourKey($counter, now()->subHours($i)->format('YmdH')), 0);
        }

        return $total;
    }

    private static function hourKey(string $counter, string $hour): string
    {
        return "monitor:count:{$counter}:{$hour}";
    }
}
