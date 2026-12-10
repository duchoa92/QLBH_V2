<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Tính "lần chạy gần nhất đã đến hạn" của lịch sao lưu tự động.
 * Dùng để phát hiện lịch bị lỡ khi hệ thống tắt/chưa hoạt động đúng giờ chạy.
 */
class BackupSchedule
{
    /** Trễ quá số phút này so với giờ hẹn thì coi là "bị lỡ" và phải hỏi người dùng trước khi chạy bù. */
    public const GRACE_MINUTES = 10;

    /** Số giây đếm ngược trước khi tự chạy bù nếu không ai xác nhận (hiển thị ở thanh thông báo). */
    public const AUTO_RUN_SECONDS = 30;

    public static function latestDue(Carbon $now, string $frequency, string $time, int $weekday, int $monthday): ?Carbon
    {
        [$hour, $minute] = array_map('intval', array_pad(explode(':', $time), 2, '0'));
        $at = static fn (Carbon $day): Carbon => $day->copy()->setTime($hour, $minute, 0);

        if ($frequency === 'weekly') {
            $candidate = $at($now)->subDays((($now->dayOfWeek - $weekday) % 7 + 7) % 7);
            if ($candidate->gt($now)) {
                $candidate->subWeek();
            }

            return $candidate;
        }

        if ($frequency === 'monthly') {
            for ($back = 0; $back < 2; $back++) {
                $base = $now->copy()->startOfMonth()->subMonthsNoOverflow($back);
                $candidate = $at($base->copy()->day(min($monthday, $base->daysInMonth)));
                if ($candidate->lte($now)) {
                    return $candidate;
                }
            }

            return null;
        }

        $candidate = $at($now);

        return $candidate->lte($now) ? $candidate : $candidate->subDay();
    }

    /**
     * Đã có bản sao lưu nào (tự động, thủ công hay chạy bù) hoàn tất từ giờ hẹn trở đi chưa?
     * Có rồi thì lượt lỡ đó coi như đã được thực hiện: bỏ qua để không sao lưu trùng.
     */
    public static function coveredSince(Carbon $occurrence): bool
    {
        $last = setting('backup_last_created_at');
        if (! $last) {
            return false;
        }
        try {
            return Carbon::parse((string) $last)->gte($occurrence);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Xóa dấu "lịch bị lỡ" và đánh dấu kỳ này đã xử lý. */
    public static function markHandled(string $slot): void
    {
        \App\Models\Setting::set('backup_last_slot', $slot);
        \App\Models\Setting::forget('backup_missed_slot');
        \App\Models\Setting::forget('backup_missed_at');
    }

    /** Khóa kỳ chạy: cùng khóa nghĩa là đã xử lý rồi (khớp với backup_last_slot). */
    public static function slotKey(string $frequency, Carbon $occurrence): string
    {
        return $frequency.':'.match ($frequency) {
            'weekly' => $occurrence->format('o-\WW'),
            'monthly' => $occurrence->format('Y-m'),
            default => $occurrence->format('Y-m-d'),
        };
    }
}
