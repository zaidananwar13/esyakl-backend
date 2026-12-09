<?php

namespace Tests\Unit;

use App\Console\Commands\Support\BackupCipher;
use App\Services\Monitoring\AlertService;
use App\Support\Monitoring\CheckResult;
use App\Support\Monitoring\ExceptionReporter;
use App\Support\Monitoring\Monitor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class InfraBackupAndMonitoringTest extends TestCase
{
    public function test_backup_cipher_round_trip_and_tamper_detection(): void
    {
        $key = base64_encode(random_bytes(32));
        $cipher = BackupCipher::fromKey($key, 64);

        $src = tempnam(sys_get_temp_dir(), 'estest');
        $enc = $src.'.enc';
        $dec = $src.'.dec';

        try {
            $payload = "PGDMP\x01\x02".str_repeat('ArabicGo-Backup-Payload-', 20);
            file_put_contents($src, $payload);

            $cipher->encryptFile($src, $enc);
            $this->assertTrue(BackupCipher::isEncryptedFile($enc));

            $cipher->decryptFile($enc, $dec);
            $this->assertSame($payload, file_get_contents($dec));

            // Wrong key must fail authentication.
            $wrongCipher = BackupCipher::fromKey(base64_encode(random_bytes(32)), 64);
            $this->expectException(RuntimeException::class);
            $wrongCipher->decryptFile($enc, $dec.'.bad');
        } finally {
            @unlink($src);
            @unlink($enc);
            @unlink($dec);
            @unlink($dec.'.bad');
        }
    }

    public function test_exception_reporter_scrubs_sensitive_data_and_deduplicates(): void
    {
        config([
            'monitoring.server_name' => 'esyakl-test',
            'monitoring.telegram.bot_token' => 'fake-token',
            'monitoring.telegram.chat_id' => '12345',
            'monitoring.cache_store' => 'array',
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $reporter = new ExceptionReporter;

        $reportOnce = fn () => $reporter->report(new RuntimeException('Gagal kirim ke user@example.com nomor 081234567890 ?token=rahasia'));
        $reportOnce();
        $reportOnce();

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $text = $request['text'] ?? '';

            return str_contains($text, '[esyakl-test]')
                && str_contains($text, '[email]')
                && str_contains($text, '[angka]')
                && ! str_contains($text, 'user@example.com')
                && ! str_contains($text, '081234567890')
                && ! str_contains($text, 'rahasia');
        });
    }

    public function test_exception_reporter_hides_sql_bindings_on_query_exception(): void
    {
        config([
            'monitoring.server_name' => 'esyakl-test',
            'monitoring.telegram.bot_token' => 'fake-token',
            'monitoring.telegram.chat_id' => '12345',
            'monitoring.cache_store' => 'array',
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $pdoException = new \PDOException('SQLSTATE[42P01]: Undefined table');
        $queryException = new QueryException('pgsql', 'select * from users where secret = ?', ['TOP_SECRET_VALUE'], $pdoException);

        (new ExceptionReporter)->report($queryException);

        Http::assertSent(function ($request) {
            $text = $request['text'] ?? '';

            return str_contains($text, 'query database gagal')
                && ! str_contains($text, 'TOP_SECRET_VALUE');
        });
    }

    public function test_alert_service_deduplicates_and_notifies_recovery(): void
    {
        config([
            'monitoring.server_name' => 'esyakl-test',
            'monitoring.telegram.bot_token' => 'fake-token',
            'monitoring.telegram.chat_id' => '12345',
            'monitoring.cache_store' => 'array',
            'monitoring.repeat_minutes' => 60,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $alerts = new AlertService;

        $alerts->process([CheckResult::critical('database', 'Database', 'PostgreSQL down')]);
        $alerts->process([CheckResult::critical('database', 'Database', 'PostgreSQL down')]);
        $alerts->process([CheckResult::ok('database', 'Database', 'PostgreSQL terhubung')]);

        Http::assertSentCount(2);
        $this->assertTrue(Monitor::telegramEnabled());
    }
}
