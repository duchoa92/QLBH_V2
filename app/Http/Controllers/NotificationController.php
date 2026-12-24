<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use App\Models\Repair;
use App\Models\RecurringExpense;
use App\Support\RevenueAlert;

class NotificationController extends Controller
{
    /** @var array<string, bool> */
    private array $expenseReminderState = [];

    public function index(Request $request): JsonResponse
    {
        $this->dispatchDueReminders();
        $user = $request->user();
        $notifications = $user->notifications()->latest()->cursor()
            ->filter(fn ($notification): bool => $this->userCanViewNotification($user, $notification->data ?? []))
            ->take(30)
            ->map(fn ($notification): array => [
                'id' => $notification->id,
                'title' => $notification->data['title'] ?? 'Thông báo hệ thống',
                'message' => $notification->data['message'] ?? '',
                'type' => $notification->data['type'] ?? 'info',
                'level' => $this->notificationLevel($notification->data),
                'short' => $notification->data['short'] ?? null,
                'details' => $this->notificationDetails($notification->data),
                'category' => $this->notificationCategory($notification->data),
                'url' => $this->notificationPath($notification->data),
                'action_label' => $notification->data['action_label'] ?? $this->actionLabel($this->notificationPath($notification->data)),
                'read' => $notification->read_at !== null,
                'time' => $notification->created_at?->diffForHumans(),
            ])->values();
        // Việc cần làm (phiếu sửa) hiện cùng danh sách nhưng không lưu và không tính vào số chưa đọc.
        $notifications = $this->liveTodoItems($user)->concat($notifications)->values();
        $visibleUnreadCount = $user->unreadNotifications()->cursor()
            ->filter(fn ($notification): bool => $this->userCanViewNotification($user, $notification->data ?? []))
            ->count();

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $visibleUnreadCount,
        ]);
    }

    private function userCanViewNotification($user, array $notification): bool
    {
        // Theo Thiết lập → Thông báo & cảnh báo.
        if (($notification['reminder_kind'] ?? null) === 'recurring_expense' && ! RevenueAlert::flag('notice_show_expenses', true)) {
            return false;
        }
        if (($notification['reminder_kind'] ?? null) === 'revenue_alert' && ! RevenueAlert::flag('notice_bell_enabled', true)) {
            return false;
        }

        if (($notification['reminder_kind'] ?? null) === 'recurring_expense' && ! $this->expenseStillDue($notification)) {
            return false;
        }

        $permission = $notification['required_permission'] ?? null;
        if (! is_string($permission) || $permission === '') {
            $url = $this->internalPath($notification['url'] ?? null);
            $path = $url ? parse_url($url, PHP_URL_PATH) : null;
            $permission = match (true) {
                is_string($path) && preg_match('#^/records/sale/\d+$#', $path) === 1,
                is_string($path) && str_starts_with($path, '/sales') => 'sales.view',
                is_string($path) && preg_match('#^/records/repair/\d+$#', $path) === 1,
                is_string($path) && str_starts_with($path, '/repairs') => 'repairs.view',
                is_string($path) && str_starts_with($path, '/pos') => 'pos.access',
                is_string($path) && str_starts_with($path, '/expenses') => 'expenses.view',
                is_string($path) && str_starts_with($path, '/debts/customers') => 'customer_debts.view',
                is_string($path) && str_starts_with($path, '/debts/suppliers') => 'supplier_debts.view',
                ($notification['type'] ?? null) === 'sale' => 'sales.view',
                ($notification['type'] ?? null) === 'repair' => 'repairs.view',
                ($notification['reminder_kind'] ?? null) === 'recurring_expense' => 'expenses.view',
                ($notification['reminder_kind'] ?? null) === 'debt' && ($notification['party_type'] ?? null) === 'customer' => 'customer_debts.view',
                ($notification['reminder_kind'] ?? null) === 'debt' && ($notification['party_type'] ?? null) === 'supplier' => 'supplier_debts.view',
                default => null,
            };
        }

        return $permission === null || $user->can($permission);
    }

    /** Nhắc chi phí chỉ còn hiện khi lịch đang bật, đúng kỳ đến hạn và kỳ đó chưa thanh toán. */
    private function expenseStillDue(array $data): bool
    {
        $key = (string) ($data['reminder_key'] ?? '');
        if (preg_match('/^expense:(\d+):(\d{4}-\d{2})$/', $key, $parts) !== 1) {
            return true;
        }

        return $this->expenseReminderState[$key] ??= (function () use ($parts): bool {
            $schedule = RecurringExpense::query()->find((int) $parts[1]);

            return $schedule !== null
                && $schedule->is_active
                && $schedule->isDueInPeriod($parts[2])
                && ! $schedule->payments()->where('period', $parts[2])->exists();
        })();
    }

    /**
     * Mục "việc cần làm" tính trực tiếp từ dữ liệu (không lưu CSDL), cùng nội dung với Tổng quan.
     */
    private function liveTodoItems($user): Collection
    {
        if (! RevenueAlert::flag('notice_bell_enabled', true)
            || ! RevenueAlert::flag('notice_show_todos', true)
            || ! $user->can('repairs.view')) {
            return collect();
        }

        $counts = Repair::query()
            ->whereIn('status', ['pending', 'repairing', 'done'])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $definitions = [
            'pending' => ['Đơn sửa đang chờ sửa', 'phiếu mới tiếp nhận, chưa bắt đầu sửa'],
            'repairing' => ['Đơn đang sửa', 'phiếu đang được xử lý'],
            'done' => ['Đơn đã sửa xong, chờ trả khách', 'phiếu hoàn tất, cần liên hệ khách đến lấy'],
        ];

        $items = collect();
        foreach ($definitions as $status => [$title, $hint]) {
            $count = (int) ($counts[$status] ?? 0);
            if ($count <= 0) {
                continue;
            }
            $items->push([
                'id' => "live:repair-{$status}",
                'title' => $title,
                'message' => "{$count} {$hint}",
                'type' => 'repair',
                'level' => 'info',
                'short' => "{$count} phiếu",
                'details' => [['label' => 'Số phiếu', 'value' => (string) $count]],
                'category' => 'repair',
                'url' => "/repairs?status={$status}",
                'action_label' => 'Xem danh sách phiếu',
                'read' => true,
                'live' => true,
                'time' => 'Việc cần làm',
            ]);
        }

        return $items;
    }

    private function dispatchDueReminders(): void
    {
        // Cảnh báo ngưỡng doanh thu: kiểm tra tối đa 5 phút một lần vì doanh thu thay đổi trong ngày.
        $revenueKey = 'system_reminder_check:revenue-alert';
        if (Cache::add($revenueKey, true, now()->addMinutes(5))) {
            try {
                RevenueAlert::notifyIfNeeded();
            } catch (\Throwable) {
                Cache::forget($revenueKey);
            }
        }

        $today = now()->toDateString();
        $dailyKey = 'system_reminder_check:expenses:' . $today;
        if (Cache::add($dailyKey, true, now()->addHours(36))) {
            try {
                Artisan::call('system:send-reminders');
            } catch (\Throwable) {
                Cache::forget($dailyKey);
            }
        }

        $weekKey = 'system_reminder_check:debts:' . now()->startOfWeek(Carbon::MONDAY)->toDateString();
        if (Cache::add($weekKey, true, now()->addDays(8))) {
            try {
                Artisan::call('system:send-debt-reminders');
            } catch (\Throwable) {
                Cache::forget($weekKey);
            }
        }
    }

    private function internalPath(mixed $url): ?string
    {
        if (!is_string($url) || $url === '') return null;
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//')) return null;
        $query = parse_url($url, PHP_URL_QUERY);
        return $path.($query ? '?'.$query : '');
    }

    private function notificationPath(array $data): ?string
    {
        $url = $this->internalPath($data['url'] ?? null);
        if (! $url) return null;

        $path = parse_url($url, PHP_URL_PATH);
        if (is_string($path) && preg_match('#^/records/sale/(\d+)$#', $path, $matches)) {
            return route('sales.index', ['open_sale' => (int) $matches[1]], false);
        }
        if (is_string($path) && preg_match('#^/records/repair/(\d+)$#', $path, $matches)) {
            return route('repairs.index', ['open_repair' => (int) $matches[1]], false);
        }

        return $url;
    }

    /** Mức độ quan trọng: danger (khẩn) > warning (cần chú ý) > info (thông tin). */
    private function notificationLevel(array $data): string
    {
        $level = $data['level'] ?? null;
        if (in_array($level, ['danger', 'warning', 'info'], true)) {
            return $level;
        }

        return ($data['type'] ?? null) === 'warning' ? 'warning' : 'info';
    }

    /** @return array<int, array{label: string, value: string}> */
    private function notificationDetails(array $data): array
    {
        $rows = $data['details'] ?? [];
        if (! is_array($rows)) {
            return [];
        }

        return collect($rows)
            ->filter(fn ($row): bool => is_array($row) && isset($row['label'], $row['value']))
            ->map(fn (array $row): array => ['label' => (string) $row['label'], 'value' => (string) $row['value']])
            ->values()
            ->all();
    }

    private function actionLabel(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (true) {
            str_starts_with($path, '/pos') => 'Mở POS',
            str_starts_with($path, '/sales') => 'Xem hóa đơn',
            str_starts_with($path, '/repairs') => 'Xem phiếu sửa',
            str_starts_with($path, '/expenses') => 'Mở lịch chi phí',
            str_starts_with($path, '/debts') => 'Mở công nợ',
            str_starts_with($path, '/tax-declaration') => 'Xem kê khai thuế',
            default => 'Mở trang liên quan',
        };
    }

    private function notificationCategory(array $data): string
    {
        $path = parse_url($this->internalPath($data['url'] ?? null) ?? '', PHP_URL_PATH);
        if (($data['type'] ?? null) === 'sale'
            || (is_string($path) && (str_starts_with($path, '/sales') || str_starts_with($path, '/pos')))) {
            return 'order';
        }
        if (($data['type'] ?? null) === 'repair'
            || (is_string($path) && (str_starts_with($path, '/repairs') || preg_match('#^/records/repair/\d+$#', $path) === 1))) {
            return 'repair';
        }

        return 'system';
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        $request->user()->notifications()->whereKey($notification)->firstOrFail()->markAsRead();

        return response()->json(['success' => true]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['success' => true]);
    }

    public function destroy(Request $request, string $notification): JsonResponse
    {
        $request->user()->notifications()->whereKey($notification)->firstOrFail()->delete();

        return response()->json(['success' => true]);
    }
}
