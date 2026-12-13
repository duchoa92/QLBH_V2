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
            $repairSpent = (float) Repair::query()
                ->where('customer_id', $customerId)
                ->whereIn('status', ['done', 'returned'])
                ->sum(DB::raw('COALESCE(final_cost, estimated_cost, 0)'));

            Customer::withTrashed()->whereKey($customerId)->update([
                'total_orders' => (clone $sales)->count(),
                'total_spent' => (float) (clone $sales)->sum('grand_total') + $repairSpent,
                'last_order_at' => (clone $sales)->max('created_at'),
            ]);
        }
    }
}
