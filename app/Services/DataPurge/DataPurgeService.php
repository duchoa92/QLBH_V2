<?php

namespace App\Services\DataPurge;

use App\Http\Controllers\RepairController;
use App\Http\Controllers\SaleController;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerDebt;
use App\Models\CustomerPoint;
use App\Models\Expense;
use App\Models\OrderItemCancellation;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductImeiHistory;
use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\Sale;
use App\Models\StockImport;
use App\Models\Supplier;
use App\Models\SupplierDebt;
use App\Models\Unit;
use App\Services\CustomerPointService;
use App\Services\Stock\ImeiStockSynchronizer;
use App\Services\Stock\StockImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Xóa vĩnh viễn dữ liệu cho Super Admin.
 *
 * Mỗi loại bản ghi có: inspect() — liệt kê các chứng từ đang giữ bản ghi (kèm link) và purge() — xóa thật.
 * Nếu còn chứng từ liên quan, purge() ném PurgeBlockedException; giao diện cho xóa từng mục theo thứ tự rồi quay lại.
 * Các luồng xóa hoàn tác kho, lô FIFO, IMEI, công nợ, điểm thưởng giống luồng hủy sẵn có để số liệu không lệch.
 */
class DataPurgeService
{
    public const TYPES = [
        'sale' => ['label' => 'Hóa đơn bán hàng', 'page' => '/sales', 'search' => true],
        'stock_import' => ['label' => 'Phiếu nhập hàng', 'page' => '/stock-import', 'search' => true],
        'repair' => ['label' => 'Phiếu sửa chữa', 'page' => '/repairs', 'search' => true],
        'product' => ['label' => 'Sản phẩm', 'page' => '/products', 'search' => true],
        'imei' => ['label' => 'IMEI / Serial', 'page' => '/imeis', 'search' => true],
        'customer' => ['label' => 'Khách hàng', 'page' => '/customers', 'search' => true],
        'supplier' => ['label' => 'Nhà cung cấp', 'page' => '/suppliers', 'search' => true],
        'category' => ['label' => 'Danh mục', 'page' => '/categories', 'search' => true],
        'brand' => ['label' => 'Thương hiệu', 'page' => '/brands', 'search' => true],
        'unit' => ['label' => 'Đơn vị tính', 'page' => '/units', 'search' => true],
        'expense' => ['label' => 'Chi phí cửa hàng', 'page' => '/expenses', 'search' => true],
        'customer_payment' => ['label' => 'Phiếu thu nợ khách hàng', 'page' => '/debts', 'search' => false],
        'supplier_payment' => ['label' => 'Phiếu chi trả nợ NCC', 'page' => '/debts', 'search' => false],
    ];

    private const PAYMENT_NOTE_EXCLUDE = 'Trích tiền thừa hóa đơn%';

    /* ====================================================================
     |  TÌM KIẾM
     * ==================================================================== */

    /** @return array<int, array<string, mixed>> */
    public function search(string $type, string $term): array
    {
        $this->assertType($type);
        $term = trim($term);
        $like = "%{$term}%";
        $limit = 25;

        $rows = match ($type) {
            'sale' => Sale::query()->with('customer:id,full_name')
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('code', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('full_name', 'like', $like)->orWhere('phone', 'like', $like))))
                ->latest('id')->limit($limit)->get(),
            'stock_import' => StockImport::query()->with('supplier:id,name')
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('code', 'like', $like)
                    ->orWhere('party_name', 'like', $like)
                    ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $like))))
                ->latest('id')->limit($limit)->get(),
            'repair' => Repair::query()
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('code', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)->orWhere('device_name', 'like', $like)))
                ->latest('id')->limit($limit)->get(),
            'product' => Product::withTrashed()
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)))
                ->latest('id')->limit($limit)->get(),
            'imei' => ProductImei::withTrashed()->with('product:id,name')
                ->when($term !== '', fn ($q) => $q->where('imei', 'like', $like))
                ->latest('id')->limit($limit)->get(),
            'customer' => Customer::withTrashed()
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('full_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)->orWhere('code', 'like', $like)))
                ->latest('id')->limit($limit)->get(),
            'supplier' => Supplier::withTrashed()
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)
                    ->orWhere('phone', 'like', $like)->orWhere('code', 'like', $like)))
                ->latest('id')->limit($limit)->get(),
            'category' => Category::withTrashed()->when($term !== '', fn ($q) => $q->where('name', 'like', $like))->latest('id')->limit($limit)->get(),
            'brand' => Brand::withTrashed()->when($term !== '', fn ($q) => $q->where('name', 'like', $like))->latest('id')->limit($limit)->get(),
            'unit' => Unit::withTrashed()->when($term !== '', fn ($q) => $q->where('name', 'like', $like))->latest('id')->limit($limit)->get(),
            'expense' => Expense::query()
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('description', 'like', $like)->orWhere('category', 'like', $like)))
                ->latest('id')->limit($limit)->get(),
            default => collect(),
        };

        return $rows->map(fn ($row) => $this->describe($type, $row))->values()->all();
    }

    /* ====================================================================
     |  KIỂM TRA RÀNG BUỘC
     * ==================================================================== */

    /**
     * @return array{record: array<string, mixed>, blockers: array<int, array<string, mixed>>, effects: array<int, string>}
     */
    public function inspect(string $type, int $id): array
    {
        $model = $this->find($type, $id);

        return [
            'record' => $this->describe($type, $model),
            'blockers' => $this->blockers($type, $model),
            'effects' => $this->effects($type),
        ];
    }

    /** Điều sẽ xảy ra khi xóa (hiển thị cho Super Admin xác nhận). */
    private function effects(string $type): array
    {
        return match ($type) {
            'sale' => ['Hoàn lại tồn kho, lô FIFO và IMEI về kho.', 'Đảo công nợ và điểm thưởng của khách do hóa đơn này.', 'Xóa hẳn hóa đơn, các dòng hàng, quà tặng và lịch sử sửa. Doanh thu/lợi nhuận trong báo cáo sẽ không còn tính hóa đơn này.'],
            'stock_import' => ['Trừ lại tồn kho, lô nhập và IMEI đã nhập.', 'Đảo công nợ nhà cung cấp của phiếu này.', 'Xóa hẳn phiếu nhập và các dòng hàng.'],
            'repair' => ['Hoàn kho linh kiện đã xuất, đảo công nợ do phiếu tạo ra.', 'Phiếu chuyển vào dữ liệu đã xóa (không hiện ở danh sách).'],
            'product' => ['Xóa vĩnh viễn sản phẩm cùng biến thể, lô tồn và IMEI còn trong kho.'],
            'imei' => ['Xóa vĩnh viễn IMEI/Serial và đồng bộ lại tồn kho sản phẩm.'],
            'customer' => ['Xóa vĩnh viễn khách hàng cùng công nợ, điểm thưởng, thiết bị, hình ảnh và lịch sử liên quan.'],
            'supplier' => ['Xóa vĩnh viễn nhà cung cấp cùng sổ công nợ của nhà cung cấp.'],
            'category' => ['Xóa vĩnh viễn danh mục (cùng thuộc tính danh mục).'],
            'brand' => ['Xóa vĩnh viễn thương hiệu.'],
            'unit' => ['Xóa vĩnh viễn đơn vị tính.'],
            'expense' => ['Xóa vĩnh viễn khoản chi.'],
            'customer_payment' => ['Hủy lần thu nợ: công nợ khách tăng lại, hóa đơn trở về trạng thái còn nợ tương ứng.'],
            'supplier_payment' => ['Hủy lần chi trả nợ: công nợ nhà cung cấp tăng lại, phiếu nhập trở về trạng thái còn nợ tương ứng.'],
            default => [],
        };
    }

    /** @return array<int, array<string, mixed>> */
    private function blockers(string $type, $model): array
    {
        $groups = match ($type) {
            'sale' => [
                $this->group('customer_payment', 'đã có lần thu nợ ghi vào hóa đơn này', $this->customerPaymentRows(Sale::class, $model->id)),
                $this->group('repair', 'đã dùng hàng của hóa đơn này làm căn cứ bảo hành', Repair::query()
                    ->where('warranty_source_type', 'sale_item')
                    ->whereIn('warranty_source_id', DB::table('sale_items')->where('sale_id', $model->id)->pluck('id'))
                    ->get()),
            ],
            'stock_import' => $this->stockImportBlockers($model),
            'repair' => [
                $this->group('repair', 'đang dùng phiếu này làm căn cứ bảo hành', Repair::query()
                    ->where('warranty_source_type', 'repair')->where('warranty_source_id', $model->id)->where('id', '!=', $model->id)->get()),
                $this->group('customer_payment', 'đã có lần thu nợ ghi vào phiếu sửa này', $this->customerPaymentRows(Repair::class, $model->id)),
            ],
            'product' => $this->productBlockers($model),
            'imei' => [
                $this->group('sale', 'đang giữ IMEI này', $this->salesOfImeis([$model->id])),
            ],
            'customer' => [
                $this->group('sale', 'của khách hàng này', Sale::query()->where('customer_id', $model->id)->get()),
                $this->group('repair', 'của khách hàng này', Repair::query()->where('customer_id', $model->id)->get()),
                $this->group('stock_import', 'thu mua từ khách hàng này', StockImport::query()->where('customer_id', $model->id)->get()),
            ],
            'supplier' => [
                $this->group('stock_import', 'của nhà cung cấp này', StockImport::query()->where('supplier_id', $model->id)->get()),
            ],
            'category' => [
                $this->group('product', 'thuộc danh mục này', Product::withTrashed()->where('category_id', $model->id)->get()),
                $this->group('category', 'là danh mục con của danh mục này', Category::withTrashed()->where('parent_id', $model->id)->get()),
            ],
            'brand' => [
                $this->group('product', 'thuộc thương hiệu này', Product::withTrashed()->where('brand_id', $model->id)->get()),
            ],
            'unit' => [
                $this->group('product', 'đang dùng đơn vị này', Product::withTrashed()
                    ->where(fn ($q) => $q->where('unit_id', $model->id)->orWhere('conversion_unit_id', $model->id))->get()),
                $this->group('stock_import', 'có dòng hàng dùng đơn vị này', StockImport::query()
                    ->whereIn('id', DB::table('stock_import_items')->where('unit_id', $model->id)->pluck('stock_import_id'))->get()),
                $this->group('sale', 'có dòng hàng dùng đơn vị này', Sale::query()
                    ->whereIn('id', DB::table('sale_items')->where('unit_id', $model->id)->pluck('sale_id'))->get()),
            ],
            default => [],
        };

        return array_values(array_filter($groups));
    }

    private function stockImportBlockers(StockImport $import): array
    {
        $itemIds = DB::table('stock_import_items')->where('stock_import_id', $import->id)->pluck('id');
        $batchIds = DB::table('product_stock_batches')->whereIn('stock_import_item_id', $itemIds)->pluck('id');

        // Hóa đơn đã bán hàng của lô nhập này (theo phân bổ FIFO).
        $allocations = DB::table('sale_item_stock_batches')->whereIn('product_stock_batch_id', $batchIds);
        $saleIds = DB::table('sale_items')->whereIn('id', (clone $allocations)->whereNotNull('sale_item_id')->pluck('sale_item_id'))->pluck('sale_id')
            ->merge(DB::table('sale_item_gifts')->join('sale_items', 'sale_items.id', '=', 'sale_item_gifts.sale_item_id')
                ->whereIn('sale_item_gifts.id', (clone $allocations)->whereNotNull('sale_item_gift_id')->pluck('sale_item_gift_id'))
                ->pluck('sale_items.sale_id'));

        // Hóa đơn đã bán IMEI của phiếu này.
        $imeiIds = ProductImeiHistory::query()
            ->where('reference_type', StockImport::class)->where('reference_id', $import->id)->where('type', 'import')
            ->pluck('product_imei_id');
        $saleIds = $saleIds->merge($this->salesOfImeis($imeiIds->all())->pluck('id'))->unique();

        $repairIds = DB::table('repair_parts')
            ->whereIn('id', (clone $allocations)->whereNotNull('repair_part_id')->pluck('repair_part_id'))
            ->pluck('repair_id');

        $laterImports = StockImport::query()
            ->where('supplier_id', $import->supplier_id)->where('id', '!=', $import->id)->where('status', 'completed')
            ->whereNotNull('old_debt_allocations')->get()
            ->filter(fn (StockImport $other) => collect($other->old_debt_allocations ?? [])
                ->contains(fn ($row) => (int) ($row['stock_import_id'] ?? 0) === (int) $import->id));

        return [
            $this->group('sale', 'đã bán hàng thuộc phiếu nhập này', Sale::query()->whereIn('id', $saleIds)->where('status', '!=', 'cancelled')->get()),
            $this->group('repair', 'đã dùng linh kiện thuộc phiếu nhập này', Repair::query()->whereIn('id', $repairIds)->get()),
            $this->group('supplier_payment', 'đã có lần chi trả nợ ghi vào phiếu nhập này', $this->supplierPaymentRows($import->id)),
            $this->group('stock_import', 'đã dùng tiền thanh toán nợ cũ cho phiếu này', $laterImports),
        ];
    }

    private function productBlockers(Product $product): array
    {
        $saleIds = DB::table('sale_items')->where('product_id', $product->id)->pluck('sale_id')
            ->merge(DB::table('sale_item_gifts')->where('sale_item_gifts.product_id', $product->id)
                ->join('sale_items', 'sale_items.id', '=', 'sale_item_gifts.sale_item_id')->pluck('sale_items.sale_id'))
            ->merge($this->salesOfImeis(DB::table('product_imeis')->where('product_id', $product->id)->pluck('id')->all())->pluck('id'))
            ->unique();
        $importIds = DB::table('stock_import_items')->where('product_id', $product->id)->pluck('stock_import_id')->unique();
        $repairIds = DB::table('repair_parts')->where('product_id', $product->id)->pluck('repair_id')->unique();

        return [
            $this->group('sale', 'có bán sản phẩm này', Sale::query()->whereIn('id', $saleIds)->get()),
            $this->group('stock_import', 'có nhập sản phẩm này', StockImport::query()->whereIn('id', $importIds)->get()),
            $this->group('repair', 'có dùng sản phẩm này làm linh kiện', Repair::query()->whereIn('id', $repairIds)->get()),
        ];
    }

    private function salesOfImeis(array $imeiIds): Collection
    {
        if ($imeiIds === []) {
            return collect();
        }
        $saleIds = DB::table('sale_items')->whereIn('product_imei_id', $imeiIds)->pluck('sale_id')
            ->merge(DB::table('sale_item_gifts')->join('sale_items', 'sale_items.id', '=', 'sale_item_gifts.sale_item_id')
                ->whereIn('sale_item_gifts.product_imei_id', $imeiIds)->pluck('sale_items.sale_id'))
            ->unique();

        return Sale::query()->whereIn('id', $saleIds)->get();
    }

    /** Mỗi lần thu nợ (cùng payment_group) chỉ hiện một dòng đại diện. */
    private function customerPaymentRows(string $sourceType, int $sourceId): Collection
    {
        return CustomerDebt::query()
            ->where('source_type', $sourceType)->where('source_id', $sourceId)
            ->where('type', 'decrease')->whereNotNull('payment_method')
            ->where(fn ($q) => $q->whereNull('note')->orWhere('note', 'not like', self::PAYMENT_NOTE_EXCLUDE))
            ->orderBy('id')->get()
            ->unique(fn ($row) => $row->payment_group ?: 'row:'.$row->id)->values();
    }

    private function supplierPaymentRows(int $importId): Collection
    {
        return SupplierDebt::query()
            ->where('source_type', StockImport::class)->where('source_id', $importId)
            ->where('type', 'decrease')
            ->where(fn ($q) => $q->whereNull('note')->orWhere(fn ($n) => $n
                ->where('note', 'not like', 'Thanh toán khi tạo phiếu nhập%')
                ->where('note', 'not like', 'Thanh toán nợ cũ khi tạo phiếu nhập%')))
            ->orderBy('id')->get()
            ->unique(fn ($row) => $row->payment_group ?: 'row:'.$row->id)->values();
    }

    /* ====================================================================
     |  XÓA
     * ==================================================================== */

    public function purge(string $type, int $id): string
    {
        $model = $this->find($type, $id);
        $label = self::TYPES[$type]['label'].' '.$this->describe($type, $model)['title'];

        $blockers = $this->blockers($type, $model);
        if ($blockers !== []) {
            throw new PurgeBlockedException($blockers, "Không thể xóa {$label}: còn chứng từ liên quan. Hãy xóa các mục bên dưới trước.");
        }

        try {
            DB::transaction(fn () => $this->run($type, $model));
        } catch (ValidationException $e) {
            // Các luồng hoàn tác kiểm tra tồn kho/lô; chuyển lỗi sang dạng "bị chặn" để hiển thị rõ lý do.
            throw new PurgeBlockedException([], "Không thể xóa {$label}: ".collect($e->errors())->flatten()->first());
        }

        return "Đã xóa {$label}.";
    }

    private function run(string $type, $model): void
    {
        match ($type) {
            'sale' => $this->purgeSale($model),
            'stock_import' => $this->purgeStockImport($model),
            'repair' => $this->purgeRepair($model),
            'product' => $this->purgeProduct($model),
            'imei' => $this->purgeImeis(collect([$model->id])),
            'customer' => $this->purgeCustomer($model),
            'supplier' => $this->purgeSupplier($model),
            'category' => $model->forceDelete(),
            'brand' => $model->forceDelete(),
            'unit' => $model->forceDelete(),
            'expense' => $model->delete(),
            'customer_payment' => $this->purgeCustomerPayment($model),
            'supplier_payment' => $this->purgeSupplierPayment($model),
        };
    }

    private function purgeSale(Sale $sale): void
    {
        $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
        $controller = app(SaleController::class);

        if ($sale->status !== 'cancelled') {
            // Giống luồng hủy hóa đơn: đổi trạng thái, đồng bộ điểm, đảo công nợ rồi hoàn kho.
            $sale->update(['status' => 'cancelled', 'cancel_reason' => 'Super Admin xóa hóa đơn', 'cancelled_at' => now()]);
            app(CustomerPointService::class)->syncSale($sale, reason: 'xóa hóa đơn');
            $controller->reverseCancelledSaleDebt($sale);
            $sale->load(['items.product', 'items.variant', 'items.productImei', 'items.stockBatchAllocations', 'items.gifts.product', 'items.gifts.stockBatchAllocations']);
            foreach ($sale->items as $item) {
                $controller->restoreSaleItemStock($item);
            }
        } else {
            $controller->reverseCancelledSaleDebt($sale);
            $controller->restoreCancelledSaleImeis($sale);
        }

        CustomerDebt::query()->where('source_type', Sale::class)->where('source_id', $sale->id)->delete();
        CustomerPoint::query()->where('source_type', Sale::class)->where('source_id', $sale->id)->delete();
        OrderItemCancellation::query()->where('order_type', Sale::class)->where('order_id', $sale->id)->delete();
        $sale->delete(); // dòng hàng, quà tặng, phân bổ lô, lịch sử sửa xóa theo khóa ngoại
    }

    private function purgeStockImport(StockImport $import): void
    {
        $imeiIds = ProductImeiHistory::query()
            ->where('reference_type', StockImport::class)->where('reference_id', $import->id)->where('type', 'import')
            ->pluck('product_imei_id');

        if ($import->status !== 'cancelled') {
            // Hoàn tác tồn kho, lô, IMEI, công nợ NCC bằng luồng hủy phiếu nhập sẵn có.
            app(StockImportService::class)->cancel($import, 'Super Admin xóa phiếu nhập');
        }

        // Luồng hủy chỉ xóa mềm IMEI: xóa hẳn để mã IMEI không còn bị giữ chỗ.
        if ($imeiIds->isNotEmpty()) {
            ProductImeiHistory::query()->whereIn('product_imei_id', $imeiIds)->delete();
            ProductImei::onlyTrashed()->whereKey($imeiIds)->forceDelete();
        }

        SupplierDebt::query()->where('source_type', StockImport::class)->where('source_id', $import->id)->delete();
        OrderItemCancellation::query()->where('order_type', StockImport::class)->where('order_id', $import->id)->delete();
        StockImport::query()->whereKey($import->id)->delete(); // dòng hàng xóa theo khóa ngoại
    }

    private function purgeRepair(Repair $repair): void
    {
        $request = Request::create('/', 'DELETE');
        $request->setUserResolver(fn () => auth()->user());
        // Dùng đúng luồng xóa phiếu sửa chữa (hoàn kho linh kiện, đảo công nợ).
        app(RepairController::class)->destroy($request, $repair);
    }

    private function purgeProduct(Product $product): void
    {
        $imeiIds = DB::table('product_imeis')->where('product_id', $product->id)->pluck('id');
        $this->purgeImeis($imeiIds);

        // Linh kiện của phiếu sửa đã xóa mềm vẫn giữ tham chiếu sản phẩm.
        RepairPart::query()->where('product_id', $product->id)
            ->whereIn('repair_id', Repair::onlyTrashed()->select('id'))->delete();

        Product::withTrashed()->whereKey($product->id)->first()?->forceDelete();
    }

    private function purgeImeis(Collection $imeiIds): void
    {
        if ($imeiIds->isEmpty()) {
            return;
        }
        $productIds = ProductImei::withTrashed()->whereIn('id', $imeiIds)->pluck('product_id')->unique();
        ProductImeiHistory::query()->whereIn('product_imei_id', $imeiIds)->delete();
        ProductImei::withTrashed()->whereIn('id', $imeiIds)->get()->each->forceDelete();
        foreach ($productIds as $productId) {
            if (Product::withTrashed()->find($productId)) {
                app(ImeiStockSynchronizer::class)->sync($productId);
            }
        }
    }

    private function purgeCustomer(Customer $customer): void
    {
        Customer::withTrashed()->whereKey($customer->id)->first()?->forceDelete();
    }

    private function purgeSupplier(Supplier $supplier): void
    {
        Supplier::withTrashed()->whereKey($supplier->id)->first()?->forceDelete();
    }

    /** Hủy một lần thu nợ: trả công nợ lại cho khách và bỏ khoản đã thu khỏi hóa đơn. */
    private function purgeCustomerPayment(CustomerDebt $row): void
    {
        $rows = CustomerDebt::query()->lockForUpdate()
            ->when($row->payment_group, fn ($q) => $q->where('payment_group', $row->payment_group), fn ($q) => $q->whereKey($row->id))
            ->get();

        foreach ($rows as $line) {
            if ($line->source_type === Sale::class && $line->source_id) {
                Sale::query()->whereKey($line->source_id)->update(['paid_amount' => DB::raw('GREATEST(0, paid_amount - '.(float) $line->amount.')')]);
            }
        }
        $total = (float) $rows->sum('amount');
        $customerId = $rows->first()?->customer_id;
        if ($customerId && $total > 0) {
            Customer::withTrashed()->whereKey($customerId)->lockForUpdate()->increment('debt_balance', $total);
        }
        CustomerDebt::query()->whereIn('id', $rows->pluck('id'))->delete();
    }

    private function purgeSupplierPayment(SupplierDebt $row): void
    {
        $rows = SupplierDebt::query()->lockForUpdate()
            ->when($row->payment_group, fn ($q) => $q->where('payment_group', $row->payment_group), fn ($q) => $q->whereKey($row->id))
            ->get();

        foreach ($rows as $line) {
            if ($line->source_type === StockImport::class && $line->source_id) {
                StockImport::query()->whereKey($line->source_id)->update(['paid_amount' => DB::raw('GREATEST(0, paid_amount - '.(float) $line->amount.')')]);
            }
        }
        $total = (float) $rows->sum('amount');
        $supplierId = $rows->first()?->supplier_id;
        if ($supplierId && $total > 0) {
            Supplier::withTrashed()->whereKey($supplierId)->lockForUpdate()->increment('debt_balance', $total);
        }
        SupplierDebt::query()->whereIn('id', $rows->pluck('id'))->delete();
    }

    /* ====================================================================
     |  TIỆN ÍCH
     * ==================================================================== */

    private function assertType(string $type): void
    {
        abort_unless(isset(self::TYPES[$type]), 404, 'Loại dữ liệu không hợp lệ.');
    }

    private function find(string $type, int $id)
    {
        $this->assertType($type);

        return match ($type) {
            'sale' => Sale::query()->findOrFail($id),
            'stock_import' => StockImport::query()->findOrFail($id),
            'repair' => Repair::query()->findOrFail($id),
            'product' => Product::withTrashed()->findOrFail($id),
            'imei' => ProductImei::withTrashed()->findOrFail($id),
            'customer' => Customer::withTrashed()->findOrFail($id),
            'supplier' => Supplier::withTrashed()->findOrFail($id),
            'category' => Category::withTrashed()->findOrFail($id),
            'brand' => Brand::withTrashed()->findOrFail($id),
            'unit' => Unit::withTrashed()->findOrFail($id),
            'expense' => Expense::query()->findOrFail($id),
            'customer_payment' => CustomerDebt::query()->findOrFail($id),
            'supplier_payment' => SupplierDebt::query()->findOrFail($id),
        };
    }

    /** @return array<string, mixed>|null */
    private function group(string $type, string $reason, $models): ?array
    {
        $models = collect($models);
        if ($models->isEmpty()) {
            return null;
        }

        return [
            'type' => $type,
            'label' => self::TYPES[$type]['label'],
            'reason' => $reason,
            'count' => $models->count(),
            'items' => $models->take(50)->map(fn ($model) => $this->describe($type, $model))->values()->all(),
        ];
    }

    private function money($value): string
    {
        return number_format((float) $value, 0, ',', '.').' đ';
    }

    private function date($value): string
    {
        return $value ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y H:i') : '—';
    }

    /** @return array<string, mixed> */
    public function describe(string $type, $m): array
    {
        $page = self::TYPES[$type]['page'];
        $trashed = method_exists($m, 'trashed') && $m->trashed() ? ' · đã xóa mềm' : '';

        [$title, $subtitle, $url] = match ($type) {
            'sale' => [
                (string) $m->code,
                trim(($m->status === 'cancelled' ? 'Đã hủy · ' : '').($m->customer?->full_name ?? 'Khách lẻ').' · '.$this->money($m->grand_total).' · '.$this->date($m->created_at)),
                "{$page}?open_sale={$m->id}",
            ],
            'stock_import' => [
                (string) $m->code,
                trim(($m->status === 'cancelled' ? 'Đã hủy · ' : '').($m->supplier?->name ?? $m->party_name ?? '—').' · '.$this->money($m->grand_total).' · '.$this->date($m->import_date)),
                "{$page}?open_import={$m->id}",
            ],
            'repair' => [
                (string) $m->code,
                trim(($m->customer_name ?? '').' · '.($m->device_name ?? '').' · '.$this->money($m->final_cost ?? $m->estimated_cost ?? 0), ' ·'),
                "{$page}?search=".urlencode((string) $m->code),
            ],
            'product' => [(string) $m->name, trim('SKU '.($m->sku ?: '—').' · tồn '.(int) $m->stock.$trashed), "{$page}?search=".urlencode((string) $m->name)],
            'imei' => [(string) $m->imei, trim(($m->product?->name ?? '—').' · '.($m->status ?? '').$trashed), "/imeis/{$m->id}"],
            'customer' => [(string) $m->full_name, trim(($m->phone ?: '—').' · nợ '.$this->money($m->debt_balance).$trashed), "{$page}?search=".urlencode((string) ($m->phone ?: $m->full_name))],
            'supplier' => [(string) $m->name, trim(($m->phone ?: '—').' · nợ '.$this->money($m->debt_balance).$trashed), "{$page}?search=".urlencode((string) $m->name)],
            'category', 'brand', 'unit' => [(string) $m->name, ltrim($trashed, ' ·'), $page],
            'expense' => [(string) ($m->description ?: $m->category), $this->money($m->amount).' · '.$this->date($m->expense_date), $page],
            'customer_payment' => [
                'Thu nợ '.$this->money($m->amount),
                $this->date($m->created_at).($m->payment_group ? ' · gộp cả lần thu' : ''),
                '/debts/customers',
            ],
            'supplier_payment' => [
                'Chi trả nợ '.$this->money($m->amount),
                $this->date($m->created_at).($m->payment_group ? ' · gộp cả lần chi' : ''),
                '/debts/suppliers',
            ],
        };

        return ['type' => $type, 'id' => (int) $m->id, 'title' => $title, 'subtitle' => $subtitle, 'url' => $url];
    }
}
