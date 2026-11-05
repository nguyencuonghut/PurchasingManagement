<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Auto Backup Scheduler
Schedule::command('backup:run-scheduled')
    ->everyMinute() // Chạy mỗi phút để check xem có backup nào cần chạy không
    ->when(fn () => config('backup.app_backup_enabled')) // Tắt mặc định: không sinh tiến trình mỗi phút khi đã dùng script + NAS
    ->withoutOverlapping() // Tránh chạy đồng thời nhiều backup
    ->runInBackground() // Chạy background để không block
    ->appendOutputTo(storage_path('logs/backup-scheduler.log'));
