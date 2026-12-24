<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\TradeAdjustment;
use Illuminate\Support\Collection;

/**
 * Gắn thuộc tính `returns` (các lần đổi / trả) vào hóa đơn để hiển thị và in.
 * Chỉ đưa ra thông tin khách được xem, không có giá vốn.
 */
class SaleReturns
{
    /** @param iterable<Sale> $sales */
    public static function attach(iterable $sales): void
    {
        $sales = Collection::make($sales);
        if ($sales->isEmpty()) {
            return;
        }

        $documents = TradeAdjustment::query()
            ->whereIn('sale_id', $sales->pluck('id'))
            ->where('stage', '!=', 'rejected')
            ->where(fn ($query) => $query->where('kind', 'customer_return')
                // Bảo hành chỉ tính khi thực sự đổi máy hoặc hoàn tiền.
                ->orWhere(fn ($warranty) => $warranty->where('kind', 'customer_warranty')->whereIn('resolution', ['refund', 'exchange_now'])))
            ->with(['items.product:id,name', 'items.replacementProduct:id,name', 'replacements.product:id,name'])
            ->orderBy('id')
            ->get()
            ->groupBy('sale_id');

        $sales->each(fn (Sale $sale) => $sale->setAttribute(
            'returns',
            $documents->get($sale->id, collect())->map(fn (TradeAdjustment $doc): array => self::present($doc))->values()->all(),
        ));
    }

    private static function present(TradeAdjustment $doc): array
    {
        // Phiếu đổi trả tại quầy lưu hàng giao đổi riêng; hồ sơ bảo hành lưu ngay trên dòng hàng.
        $received = $doc->replacements->isNotEmpty()
            ? $doc->replacements->map(fn ($row): array => [
                'name' => $row->product?->name ?? 'Sản phẩm', 'quantity' => (int) $row->quantity,
                'imei' => $row->serial, 'unit_price' => (float) $row->unit_price,
            ])
            : $doc->items->filter(fn ($item): bool => (bool) $item->replacement_product_id)->map(fn ($item): array => [
                'name' => $item->replacementProduct?->name ?? 'Sản phẩm', 'quantity' => (int) ($item->replacement_quantity ?: 1),
                'imei' => $item->replacement_serial, 'unit_price' => null,
            ]);

        return [
            'id' => $doc->id,
            'code' => $doc->code,
            'type' => in_array($doc->resolution, ['exchange', 'exchange_now'], true) || $received->isNotEmpty() ? 'exchange' : 'return',
            'date' => $doc->created_at?->toIso8601String(),
            'done' => $doc->stage === 'completed',
            'reason' => $doc->reason,
            'items' => $doc->items->map(fn ($item): array => [
                'sale_item_id' => $item->sale_item_id, 'name' => $item->product?->name ?? 'Sản phẩm',
                'quantity' => (int) $item->quantity, 'imei' => $item->serial_number,
            ])->values()->all(),
            'received' => $received->values()->all(),
            'fee' => (float) $doc->fee_amount,
            'amount' => (float) $doc->total_amount,
            'customer_pays' => $doc->direction === 'receive_party',
        ];
    }
}
