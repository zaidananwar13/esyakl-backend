<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$dbBackupPing = (string) config('monitoring.healthchecks.db_backup');

Schedule::command('db:backup')
    ->dailyAt('00:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(12 * 60)
    ->runInBackground()
    ->pingOnSuccessIf($dbBackupPing !== '', $dbBackupPing)
    ->pingOnFailureIf($dbBackupPing !== '', rtrim($dbBackupPing, '/').'/fail');

$schedulerPing = (string) config('monitoring.healthchecks.scheduler');

Schedule::command('esyakl:health-check')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->pingOnSuccessIf($schedulerPing !== '', $schedulerPing);

Schedule::command('esyakl:health-check --digest')
    ->dailyAt('08:00')
    ->timezone('Asia/Jakarta');
