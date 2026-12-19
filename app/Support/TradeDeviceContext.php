<?php

namespace App\Support;

use App\Models\ProductImei;
use App\Models\Repair;
use App\Models\SaleItem;
use App\Models\Supplier;
use App\Models\TradeAdjustment;
use App\Models\TradeAdjustmentItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Gom mọi thứ cần biết về MỘT thiết bị (IMEI/Serial) để mở phiếu bảo hành / đổi trả:
 * máy là gì, bán cho ai - hóa đơn nào - giá bao nhiêu, còn hạn bảo hành nào (cửa hàng / sửa chữa / NCC),
 * đang có phiếu xử lý hay phiếu sửa nào chưa xong, và nghiệp vụ nào được phép mở.
 */
final class TradeDeviceContext
{
    /** Trạng thái IMEI do luồng bảo hành / đổi trả đặt (ngoài in_stock / sold có sẵn). */
    public const STATUS_AT_SUPPLIER = 'at_supplier';
    public const STATUS_SUPPLIER_RETURNED = 'supplier_returned';

    public const OPEN_STAGES = ['received', 'processing'];

    public static function findByCode(string $code): ?ProductImei
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        return ProductImei::query()->where(fn ($q) => $q->where('imei', $code)->orWhere('serial', $code))->first();
    }

    /** Tìm thiết bị theo IMEI/Serial, mã hóa đơn, tên/SĐT khách (đã mua) hoặc tên sản phẩm. */
    public static function search(string $term, int $limit = 12): Collection
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return collect();
        }
        $like = '%'.$term.'%';

        $ids = ProductImei::query()
            ->where(fn ($q) => $q->where('imei', 'like', $like)->orWhere('serial', 'like', $like))
            ->orderByRaw('CASE WHEN imei = ? OR serial = ? THEN 0 ELSE 1 END', [$term, $term])
            ->limit(30)->pluck('id');

        $soldIds = SaleItem::query()->whereNotNull('product_imei_id')
            ->whereHas('sale', fn ($s) => $s->where('status', '!=', 'cancelled')->where(fn ($w) => $w
                ->where('code', 'like', $like)
                ->orWhereHas('customer', fn ($c) => $c->where('full_name', 'like', $like)->orWhere('phone', 'like', $like))))
            ->latest('id')->limit(30)->pluck('product_imei_id');

        $ids = $ids->merge($soldIds);

        if (mb_strlen($term) >= 3 && $ids->count() < $limit) {
            $ids = $ids->merge(
                ProductImei::query()->whereHas('product', fn ($p) => $p->where('name', 'like', $like)->orWhere('sku', 'like', $like))
                    ->where('status', ProductImei::STATUS_SOLD)->latest('sold_at')->limit(15)->pluck('id')
            );
        }

        $imeis = ProductImei::query()
            ->with(['product:id,name,sku,warranty_days,manage_stock_by_serial', 'variant:id,product_id,sku,attributes'])
            ->whereIn('id', $ids->unique()->take($limit)->values())
            ->get()
            ->sortBy(fn (ProductImei $i) => $ids->search($i->id));

        return self::buildMany($imeis);
    }

    public static function forImei(ProductImei $imei): array
    {
        $imei->loadMissing(['product:id,name,sku,warranty_days,manage_stock_by_serial', 'variant:id,product_id,sku,attributes']);

        return self::buildMany(collect([$imei]))->first();
    }

    /** @param Collection<int, ProductImei> $imeis */
    private static function buildMany(Collection $imeis): Collection
    {
        if ($imeis->isEmpty()) {
            return collect();
        }
        $ids = $imeis->pluck('id');
        $codes = $imeis->flatMap(fn ($i) => [$i->imei, $i->serial])->filter()->unique()->values();

        $saleItems = SaleItem::query()
            ->with(['sale:id,code,customer_id,status,created_at', 'sale.customer:id,full_name,phone'])
            ->whereIn('product_imei_id', $ids)
            ->whereHas('sale', fn ($s) => $s->where('status', '!=', 'cancelled'))
            ->latest('id')->get()->groupBy('product_imei_id');

        $repairs = Repair::query()
            ->where(fn ($q) => $q->whereIn('imei', $codes)->orWhereIn('serial', $codes))
            ->latest('id')->get(['id', 'code', 'imei', 'serial', 'status', 'repair_warranty_expires_at', 'repair_warranty_voided_at', 'repair_warranty_days']);

        $cases = TradeAdjustmentItem::query()
            ->whereIn('product_imei_id', $ids)
            ->whereHas('adjustment', fn ($a) => $a->whereIn('stage', self::OPEN_STAGES))
            ->with('adjustment:id,code,kind,stage')
            ->get()->groupBy('product_imei_id');

        $suppliers = Supplier::query()->whereIn('id', $imeis->pluck('supplier_id')->filter()->unique())->pluck('name', 'id');

        return $imeis->values()->map(function (ProductImei $imei) use ($saleItems, $repairs, $cases, $suppliers): array {
            $item = $saleItems->get($imei->id)?->first();
            $sale = $item?->sale;
            $mine = array_values(array_filter([$imei->imei, $imei->serial]));
            $myRepairs = $repairs->filter(fn (Repair $r) => ($r->imei && in_array($r->imei, $mine, true)) || ($r->serial && in_array($r->serial, $mine, true)));
            $openRepair = $myRepairs->first(fn (Repair $r) => in_array($r->status, ['pending', 'repairing'], true));
            $openCases = ($cases->get($imei->id) ?? collect())->map(fn ($c) => [
                'id' => $c->adjustment->id, 'code' => $c->adjustment->code, 'kind' => $c->adjustment->kind, 'stage' => $c->adjustment->stage,
            ])->unique('id')->values();

            $quantity = max(1, (int) ($item?->quantity ?: 1));
            $paid = $item ? round((float) $item->subtotal / $quantity, 2) : null;
            $isSold = $imei->status === ProductImei::STATUS_SOLD && $item !== null;
            $inStock = $imei->status === ProductImei::STATUS_IN_STOCK;
            $busy = $openCases->isNotEmpty() || $openRepair !== null;

            $customerWarranty = self::customerWarranty($imei, $item);
            $why = fn (?string $msg) => $msg;

            return [
                'id' => $imei->id,
                'imei' => $imei->imei,
                'serial' => $imei->serial,
                'status' => $imei->status,
                'is_used' => (bool) $imei->is_used,
                'cost_price' => $imei->cost_price,
                'product' => $imei->product ? [
                    'id' => $imei->product->id, 'name' => $imei->product->name, 'sku' => $imei->product->sku,
                    'manage_stock_by_serial' => (bool) $imei->product->manage_stock_by_serial,
                ] : null,
                'variant' => $imei->variant?->attributes ? collect($imei->variant->attributes)->filter(fn ($v) => is_scalar($v) && $v !== '')->implode(' · ') : null,
                'sale' => $sale ? [
                    'id' => $sale->id, 'code' => $sale->code, 'sale_item_id' => $item->id, 'sold_at' => $sale->created_at,
                    'customer_id' => $sale->customer_id, 'customer_name' => $sale->customer?->full_name, 'customer_phone' => $sale->customer?->phone,
                    'paid_price' => $paid,
                ] : null,
                'customer_warranty' => $customerWarranty,
                'repair_warranty' => self::repairWarranty($myRepairs),
                'supplier_warranty' => self::supplierWarranty($imei),
                'supplier' => $imei->supplier_id ? ['id' => $imei->supplier_id, 'name' => $suppliers[$imei->supplier_id] ?? null] : null,
                'open_cases' => $openCases,
                'open_repair' => $openRepair ? ['id' => $openRepair->id, 'code' => $openRepair->code, 'status' => $openRepair->status] : null,
                'allowed' => [
                    'customer_warranty' => ['ok' => $isSold && ! $busy, 'reason' => $why(! $isSold ? 'Máy chưa bán cho khách (hoặc hóa đơn đã hủy).' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                    'customer_return' => ['ok' => $isSold && ! $busy, 'reason' => $why(! $isSold ? 'Máy chưa bán cho khách (hoặc hóa đơn đã hủy).' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                    'supplier_warranty' => ['ok' => $inStock && ! $busy, 'reason' => $why(! $inStock ? 'Chỉ gửi bảo hành NCC cho máy đang trong kho. Máy của khách: xử lý ở phiếu bảo hành khách rồi chọn "Gửi NCC".' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                    'supplier_return' => ['ok' => $inStock && ! $busy, 'reason' => $why(! $inStock ? 'Chỉ trả NCC máy đang trong kho.' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                ],
            ];
        });
    }

    private static function days(?Carbon $to): ?int
    {
        return $to ? (int) now()->startOfDay()->diffInDays($to->copy()->startOfDay(), false) : null;
    }

    private static function customerWarranty(ProductImei $imei, ?SaleItem $item): array
    {
        $soldAt = $imei->sold_at ? Carbon::parse($imei->sold_at) : ($item?->sale?->created_at ? Carbon::parse($item->sale->created_at) : null);
        $days = (int) ($imei->customer_warranty_days ?: ($item?->warranty_days ?: $imei->product?->warranty_days));
        $expires = $imei->customer_warranty_expires_at ? Carbon::parse($imei->customer_warranty_expires_at) : ($soldAt && $days > 0 ? $soldAt->copy()->addDays($days) : null);

        if ($imei->customer_warranty_voided_at) {
            return ['state' => 'voided', 'label' => 'Bảo hành đã bị hủy', 'expires_at' => $expires, 'remaining_days' => null, 'reason' => $imei->customer_warranty_void_reason];
        }
        if (! $soldAt && ! $expires) {
            return ['state' => 'not_sold', 'label' => 'Chưa bán cho khách', 'expires_at' => null, 'remaining_days' => null, 'reason' => null];
        }
        if (! $expires) {
            return ['state' => 'none', 'label' => 'Không có bảo hành cửa hàng', 'expires_at' => null, 'remaining_days' => null, 'reason' => null];
        }
        $remaining = self::days($expires);

        return ['state' => $remaining >= 0 ? 'active' : 'expired', 'label' => $remaining >= 0 ? 'Còn bảo hành' : 'Hết bảo hành', 'expires_at' => $expires, 'remaining_days' => $remaining, 'reason' => null];
    }

    private static function repairWarranty(Collection $repairs): array
    {
        $repair = $repairs->filter(fn (Repair $r) => $r->repair_warranty_expires_at || $r->repair_warranty_voided_at)
            ->sortByDesc(fn (Repair $r) => $r->repair_warranty_expires_at ?? $r->repair_warranty_voided_at)->first();
        if (! $repair) {
            return ['state' => 'none', 'label' => 'Chưa có bảo hành sửa chữa', 'expires_at' => null, 'remaining_days' => null, 'code' => null];
        }
        if ($repair->repair_warranty_voided_at) {
            return ['state' => 'voided', 'label' => 'BH sửa chữa đã bị hủy', 'expires_at' => $repair->repair_warranty_expires_at, 'remaining_days' => null, 'code' => $repair->code];
        }
        $remaining = self::days($repair->repair_warranty_expires_at ? Carbon::parse($repair->repair_warranty_expires_at) : null);

        return ['state' => $remaining === null ? 'none' : ($remaining >= 0 ? 'active' : 'expired'), 'label' => $remaining === null ? 'Chưa xác định hạn' : ($remaining >= 0 ? 'Còn BH sửa chữa' : 'Hết BH sửa chữa'), 'expires_at' => $repair->repair_warranty_expires_at, 'remaining_days' => $remaining, 'code' => $repair->code];
    }

    private static function supplierWarranty(ProductImei $imei): array
    {
        if (! $imei->warranty_expired_at) {
            return ['state' => 'none', 'label' => 'Không có BH nhà cung cấp', 'expires_at' => null, 'remaining_days' => null];
        }
        $expires = Carbon::parse($imei->warranty_expired_at);
        $remaining = self::days($expires);

        return ['state' => $remaining >= 0 ? 'active' : 'expired', 'label' => $remaining >= 0 ? 'Còn BH NCC' : 'Hết BH NCC', 'expires_at' => $expires, 'remaining_days' => $remaining];
    }
}
