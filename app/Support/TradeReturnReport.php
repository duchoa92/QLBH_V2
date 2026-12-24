<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Sale;
use App\Models\TradeAdjustment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ảnh hưởng của phiếu trả / đổi hàng lên doanh thu và lợi nhuận, ghi nhận vào ngày trả (report_date):
 *  - revenue_delta: âm khi hoàn tiền cho khách, cộng phí giữ lại / tiền quà hỏng / tiền khách bù thêm;
 *  - cost_delta: âm khi nhận lại hàng còn bán được (giá vốn được cộng ngược), dương khi giao hàng đổi.
 * Lợi nhuận thay đổi = revenue_delta - cost_delta.
 */
class TradeReturnReport
{
    private static function query(Carbon $from, Carbon $to)
    {
        return TradeAdjustment::query()
            ->whereNotNull('report_date')
            ->where('stage', '!=', 'rejected')
            ->whereBetween('report_date', [$from->toDateString(), $to->toDateString()]);
    }

    /** Tổng ảnh hưởng trả / đổi hàng của một khách. @return array{revenue: float, cost: float} */
    public static function forCustomer(int $customerId): array
    {
        $row = TradeAdjustment::query()
            ->whereNotNull('report_date')
            ->where('stage', '!=', 'rejected')
            ->where(fn ($query) => $query
                ->whereIn('sale_id', Sale::query()->where('customer_id', $customerId)->where('status', '!=', 'cancelled')->select('id'))
                ->orWhere(fn ($own) => $own->whereNull('sale_id')->where('party_type', 'customer')->where('party_id', $customerId)))
            ->selectRaw('COALESCE(SUM(revenue_delta), 0) as revenue, COALESCE(SUM(cost_delta), 0) as cost')
            ->first();

        return ['revenue' => (float) $row->revenue, 'cost' => (float) $row->cost];
    }

    /** @return array{revenue: float, cost: float} */
    public static function totals(Carbon $from, Carbon $to): array
    {
        $row = self::query($from, $to)->selectRaw('COALESCE(SUM(revenue_delta), 0) as revenue, COALESCE(SUM(cost_delta), 0) as cost')->first();

        return ['revenue' => (float) $row->revenue, 'cost' => (float) $row->cost];
    }

    /** @return Collection<string, array{revenue: float, cost: float}> khóa theo Y-m-d */
    public static function daily(Carbon $from, Carbon $to): Collection
    {
        return self::query($from, $to)
            ->selectRaw('DATE(report_date) as day, SUM(revenue_delta) as revenue, SUM(cost_delta) as cost')
            ->groupBy('day')->get()
            ->mapWithKeys(fn ($r) => [(string) $r->day => ['revenue' => (float) $r->revenue, 'cost' => (float) $r->cost]]);
    }
}
