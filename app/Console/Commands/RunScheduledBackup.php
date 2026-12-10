<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\BackupCloudConnection;
use App\Services\CloudBackupStorage;
use App\Services\BackupService;
use App\Support\BackupChanges;
use App\Support\BackupSchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class RunScheduledBackup extends Command
{
    protected $signature = 'backup:scheduled';
    protected $description = 'Run a database and uploaded-files backup when its configured schedule is due';

    public function handle(BackupService $service, CloudBackupStorage $cloudStorage): int
    {
        if (! filter_var(setting('backup_enabled', false), FILTER_VALIDATE_BOOLEAN)) return self::SUCCESS;

        $timezone = (string) config('app.timezone');
        $now = now();
        $frequency = (string) setting('backup_frequency', 'daily');
        $occurrence = BackupSchedule::latestDue(
            $now,
            $frequency,
            (string) setting('backup_time', '02:00'),
            (int) setting('backup_weekday', 1),
            (int) setting('backup_monthday', 1),
        );
        if ($occurrence === null) return self::SUCCESS;

        $slot = BackupSchedule::slotKey($frequency, $occurrence);
        if (setting('backup_last_slot') === $slot) return self::SUCCESS;

        // Lần chạy đến hạn trước lúc lưu cấu hình lịch thì bỏ qua (vừa bật lịch lúc 15:00 không bị tính là lỡ lịch 13:00).
        $savedAt = setting('backup_schedule_saved_at');
        if ($savedAt && $occurrence->lt(Carbon::parse($savedAt))) return self::SUCCESS;

        // Đã có bản sao lưu hoàn tất kể từ giờ hẹn (thủ công, chạy bù, máy khác...): bỏ qua lượt này để không trùng lặp.
        if (BackupSchedule::coveredSince($occurrence)) {
            BackupSchedule::markHandled($slot);
            $this->info('Scheduled backup skipped: a backup already ran since the scheduled time.');
            return self::SUCCESS;
        }

        // Chỉ sao lưu tự động khi có thay đổi dữ liệu mới từ lần sao lưu gần nhất. Không có thay đổi thì bỏ qua
        // lần này (đánh dấu đã xử lý để không kiểm tra lại mỗi phút; kỳ sau hoặc lúc tắt máy sẽ xét lại).
        if (! BackupChanges::hasPending()) {
            Setting::set('backup_last_slot', $slot);
            Setting::set('backup_last_skipped_at', Carbon::now($timezone)->toDateTimeString().' '.$timezone);
            Setting::forget('backup_missed_slot');
            Setting::forget('backup_missed_at');
            $this->info('Scheduled backup skipped: no data changes since the last backup.');
            return self::SUCCESS;
        }

        // Hệ thống tắt/chưa hoạt động đúng giờ hẹn: không tự chạy ngầm mà báo cho người dùng trên web, nơi sẽ hỏi
        // xác nhận (hoặc tự chạy sau vài giây đếm ngược) và hiện tiến trình.
        if ($occurrence->diffInMinutes($now) > BackupSchedule::GRACE_MINUTES) {
            if (setting('backup_missed_slot') !== $slot) {
                Setting::set('backup_missed_slot', $slot);
                Setting::set('backup_missed_at', $occurrence->format('Y-m-d H:i'));
                $this->info('Scheduled backup missed; waiting for confirmation on the web.');
            }
            return self::SUCCESS;
        }

        // Lịch chạy mỗi phút: sau khi sao lưu lỗi, đợi 30 phút mới thử lại thay vì tạo lại liên tục.
        $lastFailedAt = setting('backup_last_failed_at');
        if ($lastFailedAt && Carbon::parse($lastFailedAt)->gt($now->copy()->subMinutes(30))) return self::SUCCESS;

        try {
            $path = $service->create();
            foreach (BackupCloudConnection::where('enabled', true)->whereIn('provider', BackupCloudConnection::SUPPORTED_PROVIDERS)->get() as $connection) {
                $cloudStorage->upload($connection, $path, basename($path));
            }
            Setting::set('backup_last_slot', $slot);
            Setting::set('backup_last_run', Carbon::now($timezone)->toDateTimeString().' '.$timezone);
            Setting::set('backup_last_error', null);
            Setting::forget('backup_last_failed_at');
            Setting::forget('backup_last_skipped_at');
            Setting::forget('backup_missed_slot');
            Setting::forget('backup_missed_at');
            $this->info('Scheduled backup created.');
            return self::SUCCESS;
        } catch (Throwable $exception) {
            Setting::set('backup_last_error', $exception->getMessage());
            Setting::set('backup_last_failed_at', $now->toDateTimeString());
            report($exception);
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }
}
