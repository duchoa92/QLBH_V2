<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Tính lại số đơn, tổng chi tiêu, lần mua gần nhất từ dữ liệu gốc (không cộng/trừ dồn)
 * nên gọi bao nhiêu lần cũng ra cùng kết quả.
 */
class CustomerStatsService
{
    public static function sync(int|string|null ...$customerIds): void
    {
        foreach (array_unique(array_filter(array_map('intval', $customerIds))) as $customerId) {
            $sales = Sale::query()->where('customer_id', $customerId)->where('status', 'completed');
            // Phiếu sửa đã hoàn tất/trả máy cũng tính là một đơn của khách.
            $repairs = Repair::query()
                ->where('customer_id', $customerId)
                ->whereIn('status', ['done', 'returned']);
            $repairSpent = (float) (clone $repairs)->sum(DB::raw('COALESCE(final_cost, estimated_cost, 0)'));
            $lastSale = (clone $sales)->max('created_at');
            $lastRepair = (clone $repairs)->max('updated_at');
            $lastOrderAt = collect([$lastSale, $lastRepair])->filter()->max();

            Customer::withTrashed()->whereKey($customerId)->update([
                'total_orders' => (clone $sales)->count() + (clone $repairs)->count(),
                // Trả / đổi hàng phải được trừ khỏi tổng chi tiêu.
                'total_spent' => max(0, (float) (clone $sales)->sum('grand_total') + $repairSpent + \App\Support\TradeReturnReport::forCustomer($customerId)['revenue']),
                'last_order_at' => $lastOrderAt,
            ]);
        }
    }
}
