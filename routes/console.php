<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Nhịp tim của lịch chạy nền: website dựa vào đây để cảnh báo khi cron/Scheduled Task không chạy.
Schedule::call(fn () => Cache::forever('scheduler.heartbeat', now()->timestamp))->everyMinute()->name('scheduler-heartbeat');
// runInBackground: sao lưu có thể chạy vài phút, không để nó chặn nhịp tim và các việc khác của schedule:run.
Schedule::command('backup:scheduled')->everyMinute()->withoutOverlapping(60)->runInBackground();
// Camera/nhận diện: chỉ chạy khi Cài đặt bật; tự bật lại sau khi khởi động máy, tự dừng khi Cài đặt tắt.
Schedule::command('camera-platform:watch')->everyTwoMinutes()->withoutOverlapping(10)->runInBackground();
Schedule::command('work-shifts:prune')->dailyAt('00:10')->withoutOverlapping();
Schedule::command('exports:prune')->dailyAt('00:20')->withoutOverlapping();
Schedule::command('portal:expire-redemptions')->hourly()->withoutOverlapping();
Schedule::command('customer-visits:prune')->dailyAt('00:30')->withoutOverlapping();
Schedule::command('system:send-reminders')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('system:send-debt-reminders')->weeklyOn(1, '08:00')->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
