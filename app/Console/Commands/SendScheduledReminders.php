<?php

namespace App\Console\Commands;

use App\Models\RecurringExpense;
use App\Notifications\SystemNotification;
use App\Support\NotificationRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

class SendScheduledReminders extends Command
{
    protected $signature = 'system:send-reminders';

    protected $description = 'Send system notifications for scheduled recurring expenses';

    public function handle(): int
    {
        $today = now()->startOfDay();
        $users = NotificationRecipients::withPermission('expenses.view');
        if ($users->isEmpty()) return self::SUCCESS;

        foreach (RecurringExpense::query()->where('is_active', true)->get() as $schedule) {
            foreach ([$today->copy(), $today->copy()->addMonthNoOverflow()->startOfMonth()] as $monthStart) {
                $period = $monthStart->format('Y-m');
                if (! $schedule->isDueInPeriod($period)) continue; // tháng không đến hạn thì không nhắc
                if ($schedule->payments()->where('period', $period)->exists()) continue;

                $dueDate = $monthStart->copy()->day(min((int) $schedule->due_day, $monthStart->daysInMonth));
                $daysUntil = (int) $today->diffInDays($dueDate, false);
                $inReminderWindow = $daysUntil <= (int) $schedule->remind_days
                    && ($daysUntil >= 0 || $period === $today->format('Y-m'));
                if (! $inReminderWindow) continue;

                $key = "expense:{$schedule->id}:{$period}";
                if (! Cache::add('system_reminder:' . $key, true, now()->addYear())) continue;

                $amountText = $schedule->calc_type === 'meter'
                    ? 'Theo công tơ'
                    : number_format((float) $schedule->amount, 0, ',', '.') . ' đ';
                // Ghi ngày hạn thay vì "còn/quá N ngày" để nội dung đã lưu không bị cũ đi.
                $status = $daysUntil < 0 ? 'Quá hạn' : ($daysUntil === 0 ? 'Đến hạn hôm nay' : 'Sắp đến hạn');
                $message = "{$amountText} · hạn " . $dueDate->format('d/m/Y');
                Notification::send($users, new SystemNotification(
                    "{$status}: {$schedule->description}",
                    $message,
                    $daysUntil < 0 ? 'warning' : 'info',
                    route('expenses.index', ['month' => $period, 'open_schedule' => $schedule->id], false),
                    [
                        'reminder_key' => $key, 'reminder_kind' => 'recurring_expense', 'period' => $period, 'required_permission' => 'expenses.view',
                        'level' => $daysUntil <= 0 ? 'danger' : 'warning',
                        'short' => $message,
                        'details' => [
                            ['label' => 'Số tiền', 'value' => $amountText],
                            ['label' => 'Hạn thanh toán', 'value' => $dueDate->format('d/m/Y')],
                        ],
                        'action_label' => 'Mở lịch chi phí',
                    ]
                ));
            }
        }

        return self::SUCCESS;
    }
}
