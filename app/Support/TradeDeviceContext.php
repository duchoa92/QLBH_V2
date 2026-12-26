<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductVariant;
use App\Models\Repair;
use App\Models\StockImportItem;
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
    /** Máy lỗi đã nhận lại từ khách (đã giao máy khác đổi), đang chờ gửi / đổi với nhà cung cấp. Không tính vào tồn bán được. */
    public const STATUS_DEFECTIVE = 'defective';

    public const OPEN_STAGES = ['received', 'processing'];

    /** Bỏ ký tự điều khiển (đầu đọc mã vạch hay gửi kèm Enter/Tab) và khoảng trắng thừa. */
    public static function clean(string $term): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $term));
    }

    public static function findByCode(string $code): ?ProductImei
    {
        $code = self::clean($code);
        if ($code === '') {
            return null;
        }

        return ProductImei::query()->where(fn ($q) => $q->where('imei', $code)->orWhere('serial', $code))->first();
    }

    /** Tìm thiết bị theo IMEI/Serial, mã hóa đơn, tên/SĐT khách (đã mua) hoặc tên sản phẩm. */
    /**
     * NCC mặc định theo sản phẩm: nhà cung cấp của lần nhập gần nhất có sản phẩm đó.
     *
     * @param  iterable<int, mixed>  $productIds
     * @return array<int, array{id: int, name: ?string}>
     */
    public static function supplierMapForProducts(iterable $productIds): array
    {
        $ids = collect($productIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $rows = StockImportItem::query()->whereIn('product_id', $ids)
            ->whereHas('stockImport', fn ($q) => $q->whereNotNull('supplier_id'))
            ->with('stockImport:id,supplier_id')
            ->latest('id')->get(['id', 'product_id', 'stock_import_id'])->unique('product_id');
        $names = Supplier::query()->whereIn('id', $rows->map(fn ($r) => $r->stockImport?->supplier_id)->filter()->unique())->pluck('name', 'id');
        $map = [];
        foreach ($rows as $row) {
            $sid = $row->stockImport?->supplier_id;
            if ($sid) {
                $map[(int) $row->product_id] = ['id' => (int) $sid, 'name' => $names[$sid] ?? null];
            }
        }

        return $map;
    }

    /** $forSupplier: lập phiếu gửi NCC / trả NCC → tìm cả máy còn trong kho (chưa bán) và máy lỗi đã nhận, không chỉ máy đã bán. */
    public static function search(string $term, int $limit = 12, bool $forSupplier = false): Collection
    {
        $term = self::clean($term);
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
                    ->whereIn('status', $forSupplier ? [ProductImei::STATUS_IN_STOCK, self::STATUS_DEFECTIVE] : [ProductImei::STATUS_SOLD])
                    ->latest($forSupplier ? 'id' : 'sold_at')->limit(15)->pluck('id')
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

        $exchanged = TradeAdjustmentItem::query()
            ->whereIn('replacement_imei_id', $ids)
            ->with(['saleItem.sale:id,code,customer_id,status,created_at', 'saleItem.sale.customer:id,full_name,phone'])
            ->latest('id')->get()->unique('replacement_imei_id')->keyBy('replacement_imei_id');

        $productSuppliers = self::supplierMapForProducts($imeis->pluck('product_id'));

        return $imeis->values()->map(function (ProductImei $imei) use ($saleItems, $repairs, $cases, $suppliers, $exchanged, $productSuppliers): array {
            // Máy được đổi cho khách (1 đổi 1) chưa có dòng hóa đơn riêng: lấy hóa đơn gốc của máy cũ để vẫn bảo hành / đổi trả tiếp được.
            $item = $saleItems->get($imei->id)?->first() ?? $exchanged->get($imei->id)?->saleItem;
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
            $defective = $imei->status === self::STATUS_DEFECTIVE;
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
                // NCC mặc định: nhà cung cấp ghi trên máy, không có thì nhà cung cấp của lần nhập gần nhất của sản phẩm.
                'supplier' => $imei->supplier_id
                    ? ['id' => $imei->supplier_id, 'name' => $suppliers[$imei->supplier_id] ?? null]
                    : ($productSuppliers[$imei->product_id] ?? null),
                'open_cases' => $openCases,
                'open_repair' => $openRepair ? ['id' => $openRepair->id, 'code' => $openRepair->code, 'status' => $openRepair->status] : null,
                'allowed' => [
                    'customer_warranty' => ['ok' => $isSold && ! $busy, 'reason' => $why(! $isSold ? 'Máy chưa bán cho khách (hoặc hóa đơn đã hủy).' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                    'customer_return' => ['ok' => $isSold && ! $busy, 'reason' => $why(! $isSold ? 'Máy chưa bán cho khách (hoặc hóa đơn đã hủy).' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                    'supplier_warranty' => ['ok' => ($inStock || $defective) && ! $busy, 'reason' => $why(! ($inStock || $defective) ? 'Chỉ gửi bảo hành NCC cho máy đang trong kho hoặc máy lỗi đã nhận từ khách. Máy của khách: xử lý ở phiếu bảo hành khách rồi chọn "Gửi NCC".' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                    'supplier_return' => ['ok' => $inStock && ! $busy, 'reason' => $why(! $inStock ? 'Chỉ trả NCC máy đang trong kho.' : ($busy ? 'Máy đang có phiếu xử lý / phiếu sửa chưa hoàn tất.' : null))],
                ],
            ];
        });
    }

    /**
     * Tìm hàng để GIAO ĐỔI cho khách hoặc để chọn dòng sản phẩm; quét mã là ra ngay.
     *  - scope "stock": chỉ hàng còn bán được (IMEI/Serial còn trong kho, sản phẩm còn tồn).
     *  - scope "product": sản phẩm không theo IMEI (hoặc cả sản phẩm IMEI khi $withImeiProducts) để lập phiếu thủ công.
     * Khớp chính xác (IMEI/Serial, mã vạch biến thể, SKU) được ưu tiên; không có mới tìm gần đúng theo tên.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function lookup(string $term, string $scope = 'stock', bool $withImeiProducts = false, int $limit = 15): Collection
    {
        $options = self::lookupRaw($term, $scope, $withImeiProducts, $limit);
        $map = self::supplierMapForProducts($options->pluck('product_id'));

        // Gắn NCC mặc định (của máy, hoặc của lần nhập gần nhất) để form tự chọn nhà cung cấp.
        $resolved = $options->map(fn (array $o): array => $o + ['_sid' => $o['supplier_id'] ?? ($map[$o['product_id']]['id'] ?? null)]);
        $names = Supplier::query()->whereIn('id', $resolved->pluck('_sid')->filter()->unique())->pluck('name', 'id');

        return $resolved->map(function (array $o) use ($names): array {
            $sid = $o['_sid'];
            unset($o['_sid']);

            return array_merge($o, ['supplier_id' => $sid, 'supplier_name' => $sid ? ($names[$sid] ?? null) : null]);
        })->values();
    }

    private static function lookupRaw(string $term, string $scope, bool $withImeiProducts, int $limit): Collection
    {
        $term = self::clean($term);
        if ($term === '') {
            return collect();
        }
        $stockOnly = $scope === 'stock';

        $imeiOption = fn (ProductImei $i): array => [
            'type' => 'imei', 'id' => $i->id, 'product_id' => $i->product_id,
            'name' => trim(($i->product?->name ?? 'Thiết bị').($i->variant?->attributes ? ' · '.collect($i->variant->attributes)->filter(fn ($v) => is_scalar($v) && $v !== '')->implode(' · ') : '')),
            'code' => $i->imei ?: $i->serial, 'serial' => $i->serial,
            // Máy chưa đặt giá riêng (0) thì lấy giá biến thể, rồi giá sản phẩm.
            'sell_price' => (float) ($i->sell_price > 0 ? $i->sell_price : ($i->variant?->sell_price > 0 ? $i->variant->sell_price : $i->product?->sell_price)),
            'cost_price' => (float) $i->cost_price, 'supplier_id' => $i->supplier_id,
        ];
        $productOption = fn (Product $p): array => [
            'type' => 'product', 'product_id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'stock' => (int) $p->stock,
            'manage_stock_by_serial' => (bool) ($p->manage_stock_by_serial || $p->product_type === 'imei'),
            'has_variants' => $p->variants()->where('is_active', true)->exists(),
            'variants' => $p->variants()->where('is_active', true)->orderBy('id')->get()->map(fn (ProductVariant $v): array => [
                'id' => $v->id, 'sku' => $v->sku, 'stock' => (int) $v->stock, 'sell_price' => (float) $v->sell_price, 'cost_price' => (float) $v->cost_price,
                'label' => collect($v->attributes)->filter(fn ($x) => is_scalar($x) && $x !== '')->implode(' · ') ?: ($v->sku ?: 'Biến thể #'.$v->id),
            ])->values(),
            'sell_price' => (float) $p->sell_price, 'cost_price' => (float) $p->cost_price,
        ];
        $inStockImeis = fn ($query) => $query->with(['product:id,name,sku,sell_price', 'variant:id,product_id,attributes,sell_price'])
            ->where('status', ProductImei::STATUS_IN_STOCK)->orderBy('imei');

        // 1) Quét IMEI / Serial: ra đúng máy đó.
        if ($stockOnly) {
            $exact = $inStockImeis(ProductImei::query())->where(fn ($q) => $q->where('imei', $term)->orWhere('serial', $term))->limit(5)->get();
            if ($exact->isNotEmpty()) {
                return $exact->map($imeiOption)->values();
            }
        }

        // 2) Quét mã vạch biến thể / SKU.
        $exactIds = ProductVariant::query()->where('barcode', $term)->pluck('product_id')
            ->merge(Product::query()->where('sku', $term)->pluck('id'))->unique()->values();
        $isUsable = fn (Product $p): bool => $p->is_active && ($withImeiProducts || $stockOnly || ! ($p->manage_stock_by_serial || $p->product_type === 'imei'));
        $exactProducts = $exactIds->isEmpty() ? collect() : Product::query()->whereIn('id', $exactIds)->get()->filter($isUsable);
        if ($exactProducts->isNotEmpty()) {
            return $exactProducts->flatMap(function (Product $p) use ($term, $stockOnly, $imeiOption, $productOption, $inStockImeis) {
                if ($stockOnly && ($p->manage_stock_by_serial || $p->product_type === 'imei')) {
                    return $inStockImeis(ProductImei::query())->where('product_id', $p->id)->limit(30)->get()->map($imeiOption);
                }

                // Quét đúng mã vạch của biến thể: báo lại để giao diện chọn sẵn.
                $variantId = ProductVariant::query()->where('product_id', $p->id)->where('barcode', $term)->value('id');

                return [$productOption($p) + ['matched_variant_id' => $variantId]];
            })->values();
        }

        // 3) Tìm gần đúng theo IMEI/Serial (còn trong kho) và theo tên / SKU / model.
        $like = '%'.$term.'%';
        $out = collect();
        if ($stockOnly && mb_strlen($term) >= 3) {
            $out = $out->merge($inStockImeis(ProductImei::query())->where(fn ($q) => $q->where('imei', 'like', $like)->orWhere('serial', 'like', $like))->limit(10)->get()->map($imeiOption));
        }
        $products = Product::query()->where('is_active', true)
            ->when(! $stockOnly && ! $withImeiProducts, fn ($q) => $q->where('manage_stock_by_serial', false)->where(fn ($t) => $t->whereNull('product_type')->orWhere('product_type', '!=', 'imei')))
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('model', 'like', $like))
            ->when($stockOnly, fn ($q) => $q->where(fn ($w) => $w->where('manage_stock_by_serial', true)->orWhere('stock', '>', 0)))
            ->orderBy('name')->limit($limit)->get();

        return $out->merge($products->map($productOption))->take($limit)->values();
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
