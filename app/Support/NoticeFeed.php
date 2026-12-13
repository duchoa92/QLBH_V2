<?php

namespace App\Support;

use App\Http\Controllers\ExpenseController;
use App\Models\Repair;
use Illuminate\Support\Facades\Cache;

/**
 * Dữ liệu thông báo của banner/chuông (nhắc chi phí, việc cần làm, ngưỡng doanh thu).
 * Dùng chung cho trang Tổng quan và được chia sẻ cho MỌI trang để banner hiện ở đâu cũng có.
 */
class NoticeFeed
{
    /** @return array{expenseReminders: array, todos: array, taxRevenueAlert: ?array} */
    public static function forCurrentUser(): array
    {
        $user = auth()->user();
        if (! $user) {
            return ['expenseReminders' => [], 'todos' => [], 'taxRevenueAlert' => null];
        }

        // Ngắn hạn để mọi trang không phải truy vấn lại ở từng lần chuyển trang.
        return Cache::remember('notice_feed:'.$user->id, 20, function (): array {
            try {
                return [
                    'expenseReminders' => RevenueAlert::flag('notice_show_expenses', true) ? ExpenseController::dashboardReminders() : [],
                    'todos' => RevenueAlert::flag('notice_show_todos', true) ? self::todos() : [],
                    'taxRevenueAlert' => RevenueAlert::evaluate(now()),
                ];
            } catch (\Throwable $e) {
                report($e);

                return ['expenseReminders' => [], 'todos' => [], 'taxRevenueAlert' => null];
            }
        });
    }

    public static function todos(): array
    {
        $user = auth()->user();
        $todos = [];

        if ($user?->can('repairs.view')) {
            $counts = Repair::query()
                ->whereIn('status', ['pending', 'repairing', 'done'])
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $definitions = [
                'pending' => ['Đơn sửa đang chờ sửa', 'phiếu mới tiếp nhận, chưa bắt đầu sửa', 'amber'],
                'repairing' => ['Đơn đang sửa', 'phiếu đang được xử lý', 'blue'],
                'done' => ['Đơn đã sửa xong, chờ trả khách', 'phiếu hoàn tất, cần liên hệ khách đến lấy', 'emerald'],
            ];

            foreach ($definitions as $status => [$title, $hint, $tone]) {
                $count = (int) ($counts[$status] ?? 0);
                if ($count > 0) {
                    $todos[] = [
                        'key' => "repair-{$status}",
                        'title' => $title,
                        'hint' => $hint,
                        'count' => $count,
                        'tone' => $tone,
                        'url' => "/repairs?status={$status}",
                    ];
                }
            }
        }

        return $todos;
    }
}
