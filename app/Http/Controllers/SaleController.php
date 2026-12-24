<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductVariant;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Models\CustomerDebt;
use App\Models\StockImportItem;
use App\Services\Stock\ImeiStockSynchronizer;
use App\Services\Stock\StockBatchAllocator;
use App\Support\PosVatCalculator;
use App\Support\FuzzyMatcher;
use App\Support\SearchRanking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SaleController extends Controller
{
    public function searchProducts(Request $request)
    {
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) return response()->json([]);
        $searchImeis = $request->boolean('search_imei');
        $saleId = $request->integer('sale_id');
        $allowNegativeStock = filter_var(setting('allow_negative_stock', false), FILTER_VALIDATE_BOOLEAN);

        $products = Product::query()
            ->where(function ($query) use ($term): void {
                FuzzyMatcher::applyTokens($query, $term, ['name', 'sku', 'model', 'search_text']);
                $query->orWhereHas('variants', fn ($variantQuery) => $variantQuery
                        ->where('barcode', $term)
                        ->orWhere('sku', 'like', "%{$term}%"));
            })
            ->when($searchImeis, function ($query) use ($term, $saleId): void {
                $query->orWhereHas('imeis', function ($imeiQuery) use ($term, $saleId): void {
                    $imeiQuery->where(function ($codes) use ($term): void {
                        $codes->where('imei', 'like', "%{$term}%")
                            ->orWhere('serial', 'like', "%{$term}%");
                    })->where(function ($availability) use ($saleId): void {
                        $availability->where('status', ProductImei::STATUS_IN_STOCK);
                        if ($saleId) {
                            $availability->orWhereHas('saleItems', fn ($items) => $items->where('sale_id', $saleId));
                        }
                    });
                });
            })
            ->with([
                'unit',
                'variants' => fn ($query) => $query->where('is_active', true),
                'stockBatches' => fn ($query) => $query
                    ->where('remaining_quantity', '>', 0)
                    ->select('id', 'product_id', 'variant_id', 'remaining_quantity', 'sell_price', 'imported_at'),
            ])
            ->when($searchImeis, function ($query) use ($term, $saleId): void {
                $query->with(['imeis' => function ($imeiQuery) use ($term, $saleId): void {
                    $imeiQuery->where(function ($codes) use ($term): void {
                        $codes->where('imei', 'like', "%{$term}%")
                            ->orWhere('serial', 'like', "%{$term}%");
                    })->where(function ($availability) use ($saleId): void {
                        $availability->where('status', ProductImei::STATUS_IN_STOCK);
                        if ($saleId) {
                            $availability->orWhereHas('saleItems', fn ($items) => $items->where('sale_id', $saleId));
                        }
                    })->with('variant:id,attributes,sell_price')->limit(10);
                }]);
            })
            ->with(['category:id,name', 'brand:id,name'])
            ->limit(48)
            ->get(['id', 'name', 'sku', 'model', 'search_keywords', 'description', 'category_id', 'brand_id', 'sell_price', 'stock', 'unit_id', 'product_type', 'manage_stock_by_serial', 'warranty_days']);

        // Chính xác nhất lên đầu, giữ 12 kết quả tốt nhất và kèm trường khớp.
        $products = SearchRanking::products($products, $term, 12);

        return $products
            ->map(function (Product $product) use ($allowNegativeStock): array {
                $matchedImei = $product->imeis?->first();
                $defaultBatch = $product->stockBatches
                    ->whereNull('variant_id')
                    ->sortBy([['imported_at', 'asc'], ['id', 'asc']])
                    ->first();

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'search_match' => $product->getAttribute('search_match'),
                    'price' => (float) ($defaultBatch?->sell_price ?: $product->sell_price),
                    'stock' => (int) $product->stock,
                    'can_sell' => $allowNegativeStock || (int) $product->stock > 0,
                    'unit_id' => $product->unit_id,
                    'unit_name' => $product->unit?->short_name ?: $product->unit?->name,
                    'is_imei' => $product->product_type === 'imei' || (bool) $product->manage_stock_by_serial,
                    'warranty_days' => (int) $product->warranty_days,
                    'allow_negative_stock' => $allowNegativeStock,
                    'matching_imei' => $matchedImei ? array_merge($matchedImei->only(['id', 'imei', 'serial', 'variant_id']), [
                        'variant_name' => collect($matchedImei->variant?->attributes ?? [])->map(fn ($value) => is_array($value) ? ($value['value'] ?? $value['label'] ?? $value['name'] ?? '') : $value)->filter()->join(' / '),
                        'effective_sell_price' => $this->effectiveImeiSellPrice($matchedImei, $product),
                    ]) : null,
                    'variants' => $product->variants->map(function ($variant) use ($product, $allowNegativeStock): array {
                        $batch = $product->stockBatches
                            ->where('variant_id', $variant->id)
                            ->sortBy([['imported_at', 'asc'], ['id', 'asc']])
                            ->first();

                        return [
                            'id' => $variant->id,
                            'name' => $product->name . ' · ' . collect($variant->attributes ?? [])->filter()->join(' / '),
                            'sku' => $variant->sku,
                            'barcode' => $variant->barcode,
                            'attributes' => $variant->attributes ?? [],
                            'sell_price' => (float) ($batch?->sell_price ?: $variant->sell_price ?: $product->sell_price),
                            'price' => (float) ($batch?->sell_price ?: $variant->sell_price ?: $product->sell_price),
                            'stock' => (int) $variant->stock,
                            'can_sell' => $allowNegativeStock || (int) $variant->stock > 0,
                        ];
                    })->values(),
                ];
            });
    }

    public function searchCustomers(Request $request)
    {
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) return response()->json([]);

        $customers = Customer::query()
            ->select('id', 'code', 'full_name', 'nickname', 'phone', 'cccd', 'email', 'address')
            ->where(function ($query) use ($term): void {
                FuzzyMatcher::applyTokens($query, $term, ['full_name', 'search_text', 'phone', 'cccd', 'code']);
            })
            ->orderBy('full_name')
            ->limit(40)
            ->get();

        return SearchRanking::customers($customers, $term, 10);
    }

    public function searchAvailableImeis(Request $request, Product $product)
    {
        $query = ProductImei::query()
            ->where('product_id', $product->id)
            ->where('status', ProductImei::STATUS_IN_STOCK);

        if ($request->filled('sale_id')) {
            $saleId = (int) $request->query('sale_id');
            $query->orWhere(function ($imeis) use ($product, $saleId): void {
                $imeis->where('product_id', $product->id)
                    ->where(function ($sold) use ($saleId): void {
                        $sold->whereHas('saleItems', fn ($items) => $items->where('sale_id', $saleId))
                            ->orWhereHas('giftSaleItems', fn ($gifts) => $gifts->whereHas('saleItem', fn ($items) => $items->where('sale_id', $saleId)));
                    });
            });
        }

        return $query->with('variant:id,attributes,sell_price')
            ->orderBy('imei')
            ->limit(100)
            ->get(['id', 'product_id', 'variant_id', 'imei', 'serial', 'status', 'sell_price', 'is_used'])
            ->map(function (ProductImei $imei) use ($product): array {
                $variantName = collect($imei->variant?->attributes ?? [])
                    ->map(function ($attribute): string {
                        if (is_array($attribute)) {
                            $attribute = $attribute['value'] ?? $attribute['label'] ?? $attribute['name'] ?? $attribute['title'] ?? $attribute['text'] ?? collect($attribute)->flatten()->filter()->join(' ');
                        }

                        return is_scalar($attribute) ? (string) $attribute : '';
                    })
                    ->filter()
                    ->join(' / ');

                return [
                    'id' => $imei->id,
                    'imei' => $imei->imei,
                    'serial' => $imei->serial,
                    'variant_id' => $imei->variant_id,
                    'variant_name' => $variantName,
                    'status' => $imei->status,
                    'is_used' => (bool) $imei->is_used,
                    'effective_sell_price' => $this->effectiveImeiSellPrice($imei, $product),
                ];
            });
    }

    private function effectiveImeiSellPrice(ProductImei $imei, Product $product): float
    {
        if ((float) $imei->sell_price > 0) return (float) $imei->sell_price;
        if ((float) ($imei->variant?->sell_price ?? 0) > 0) return (float) $imei->variant->sell_price;

        return (float) $product->sell_price;
    }

    public function edit(Sale $sale): Response
    {
        $sale->load(['customer', 'items.product.unit', 'items.product.variants' => fn ($query) => $query->where('is_active', true), 'items.variant', 'items.productImei', 'items.gifts.product', 'items.gifts.variant', 'items.gifts.productImei']);
        $blockedReason = $this->saleEditBlockedReason($sale);

        return Inertia::render('Sales/Edit', [
            'sale' => $sale,
            'customers' => Customer::query()->select('id', 'full_name', 'phone')->orderBy('full_name')->get(),
            'blockedReason' => $blockedReason,
        ]);
    }

    public function update(Request $request, Sale $sale)
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'note' => ['nullable', 'string', 'max:2000'],
            'edit_reason' => ['nullable', 'string', 'max:500'],
            'sold_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.unit_name' => ['nullable', 'string', 'max:50'],
            'items.*.conversion_factor' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'items.*.imei_id' => ['nullable', 'integer', 'exists:product_imeis,id'],
            'items.*.warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'items.*.warranty_note' => ['nullable', 'string', 'max:1000'],
            'items.*.device_screen_password' => ['nullable', 'string', 'max:255'],
            'items.*.device_screen_lock_type' => ['nullable', 'in:pin,password,pattern'],
            'items.*.device_screen_pattern' => ['nullable', 'string', 'max:255'],
            'items.*.device_account_email' => ['nullable', 'string', 'max:255'],
            'items.*.device_account_password' => ['nullable', 'string', 'max:255'],
            'items.*.note' => ['nullable', 'string', 'max:1000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['nullable', 'in:percent,amount'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'items.*.apply_vat' => ['nullable', 'boolean'],
            'items.*.gifts' => ['nullable', 'array'],
            'items.*.gifts.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.gifts.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.gifts.*.imei_id' => ['nullable', 'integer', 'exists:product_imeis,id'],
            'items.*.gifts.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.gifts.*.conversion_factor' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'paid_amount' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'payment_method' => ['required', 'in:cash,bank,mixed,card'],
            'bank_account' => ['nullable', 'string', 'max:50'],
            'cash_received_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'bank_received_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'invoice_discount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'invoice_discount_type' => ['nullable', 'in:amount,percent'],
            'extra_fee' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'extra_fee_type' => ['nullable', 'in:amount,percent'],
        ]);

        if (($data['invoice_discount_type'] ?? 'amount') === 'percent' && (float) ($data['invoice_discount'] ?? 0) > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['invoice_discount' => 'Chiết khấu phần trăm không được vượt quá 100%.']);
        }
        if (($data['extra_fee_type'] ?? 'amount') === 'percent' && (float) ($data['extra_fee'] ?? 0) > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['extra_fee' => 'Phí phụ thu phần trăm không được vượt quá 100%.']);
        }

        if ($data['payment_method'] === 'mixed') {
            $splitTotal = (float) ($data['cash_received_amount'] ?? 0) + (float) ($data['bank_received_amount'] ?? 0);
            if (abs($splitTotal - (float) $data['paid_amount']) >= 0.01) {
                throw \Illuminate\Validation\ValidationException::withMessages(['paid_amount' => 'Tiền mặt và chuyển khoản phải bằng tổng số tiền đã nhận.']);
            }
        }

        DB::transaction(function () use ($sale, $data): void {
            $sale = Sale::query()->lockForUpdate()->with([
                'items.product', 'items.variant', 'items.productImei', 'items.stockBatchAllocations',
                'items.gifts', 'items.gifts.stockBatchAllocations',
            ])->findOrFail($sale->id);
            $reason = $this->saleEditBlockedReason($sale);
            if ($reason) throw \Illuminate\Validation\ValidationException::withMessages(['sale' => $reason]);

            // Hóa đơn đã có lần thu nợ (chỉ Super Admin sửa được): không cho đổi khách vì sổ công nợ gắn theo khách.
            $laterPayments = (float) CustomerDebt::query()->where('source_type', Sale::class)->where('source_id', $sale->id)
                ->where('type', 'decrease')->whereNotNull('payment_method')->sum('amount');
            if ($laterPayments > 0 && (int) ($data['customer_id'] ?? 0) !== (int) $sale->customer_id) {
                throw \Illuminate\Validation\ValidationException::withMessages(['customer_id' => 'Hóa đơn đã có lịch sử thu nợ nên không thể đổi khách hàng. Hãy xóa phiếu thu nợ tương ứng trong Trung tâm dữ liệu trước.']);
            }

            // Điều chỉnh thời gian bán (theo công tắc của Super Admin); các bước sau đọc lại created_at.
            $editReason = $data['edit_reason'] ?? null;
            $oldSoldAt = $sale->created_at?->copy();
            $newSoldAt = \App\Support\TimeAdjustment::resolveSaleDate(auth()->user(), $data['sold_at'] ?? null, $sale->created_at);
            if ($newSoldAt) {
                $sale->created_at = $newSoldAt;
                $sale->save();
                $editReason = trim(($editReason ? $editReason . ' ' : '') . '(đổi thời gian bán: ' . ($oldSoldAt?->format('d/m/Y H:i') ?? '—') . ' → ' . $newSoldAt->format('d/m/Y H:i') . ')');
            }

            $oldInvoiceTotal = max(0, (float) $sale->grand_total);
            $oldPaidAfterRefund = max(0, (float) $sale->paid_amount - (float) $sale->change_amount);
            $oldRecognizedPaid = min($oldInvoiceTotal, $oldPaidAfterRefund);
            $oldDebt = max(0, $oldInvoiceTotal - $oldRecognizedPaid);
            $oldCustomerId = $sale->customer_id;
            $before = [
                'customer_id' => $oldCustomerId,
                'total' => $oldInvoiceTotal,
                'debt' => $oldDebt,
                'paid' => $oldRecognizedPaid,
                'discount' => (float) $sale->invoice_discount,
                'fee' => (float) $sale->extra_fee,
                'lines' => $sale->items->map(fn (SaleItem $item) => [
                    'key' => $item->product_id . '-' . $item->variant_id . '-' . $item->product_imei_id,
                    'name' => ($item->product?->name ?? 'Sản phẩm') . ($item->productImei ? ' [' . $item->productImei->imei . ']' : ''),
                    'quantity' => (int) $item->quantity,
                    'price' => (float) $item->unit_price,
                    'discount' => (float) $item->discount_amount,
                ])->all(),
            ];
            $oldImeiIds = collect();
            $imeiProductIds = collect();
            foreach ($sale->items as $oldItem) {
                if ($oldItem->product_imei_id) {
                    $oldImeiIds->push($oldItem->product_imei_id);
                    $imeiProductIds->push($oldItem->product_id);
                }
                foreach ($oldItem->gifts as $oldGift) {
                    if ($oldGift->product_imei_id) {
                        $oldImeiIds->push($oldGift->product_imei_id);
                        $imeiProductIds->push($oldGift->product_id);
                    }
                }
            }
            if ($oldImeiIds->isNotEmpty()) {
                ProductImei::query()->whereIn('id', $oldImeiIds->unique())->lockForUpdate()->get()->each(function (ProductImei $imei): void {
                    $imei->update([
                        'status' => ProductImei::STATUS_IN_STOCK,
                        'sold_at' => null,
                        'customer_warranty_days' => null,
                        'customer_warranty_expires_at' => null,
                        'customer_warranty_voided_at' => null,
                        'customer_warranty_void_reason' => null,
                        'customer_warranty_voided_by' => null,
                    ]);
                });
                $imeiProductIds->unique()->each(fn ($id) => app(ImeiStockSynchronizer::class)->sync((int) $id));
            }
            $paidAmount = round((float) $data['paid_amount'], 2);
            $subtotal = 0.0;
            $discount = 0.0;
            $vatProductIds = StockImportItem::query()
                ->whereIn('product_id', collect($data['items'])->pluck('product_id')->unique())
                ->where('has_vat', true)->where('is_used', false)
                ->distinct()
                ->pluck('product_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $newItems = [];

            foreach ($data['items'] as $row) {
                $product = Product::query()->lockForUpdate()->findOrFail($row['product_id']);
                $requiresImei = $product->product_type === 'imei' || (bool) $product->manage_stock_by_serial;
                $variant = null;
                if (!empty($row['variant_id'])) {
                    $variant = ProductVariant::query()->lockForUpdate()->where('product_id', $product->id)->where('is_active', true)->findOrFail($row['variant_id']);
                }
                $quantity = (int) $row['quantity'];
                $conversionFactor = $requiresImei ? 1 : max(1, (int) ($row['conversion_factor'] ?? 1));
                $baseQuantity = $quantity * $conversionFactor;
                $imei = null;
                if ($requiresImei) {
                    if ($quantity !== 1 || empty($row['imei_id'])) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Mỗi dòng IMEI phải có đúng một thiết bị được chọn.']);
                    $imei = ProductImei::query()->lockForUpdate()->where('product_id', $product->id)->where('status', ProductImei::STATUS_IN_STOCK)->findOrFail($row['imei_id']);
                    if ($variant && (int) $imei->variant_id !== (int) $variant->id) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'IMEI không thuộc biến thể đã chọn.']);
                    if (!$variant && $imei->variant_id) $variant = ProductVariant::query()->whereKey($imei->variant_id)->first();
                    if (collect($newItems)->contains(fn ($existing) => (int) ($existing['imei']?->id ?? 0) === (int) $imei->id)) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Không thể gán cùng một IMEI cho nhiều dòng.']);
                    $imeiProductIds->push($product->id);
                } elseif (!empty($row['imei_id'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Không được gán IMEI cho sản phẩm không quản lý IMEI.']);
                }
                $price = round((float) $row['unit_price'], 2);
                $lineTotal = $price * $quantity;
                $type = $row['discount_type'] ?? null;
                $value = round((float) ($row['discount_value'] ?? 0), 2);
                $lineDiscount = $type === 'percent' ? $lineTotal * $value / 100 : ($type === 'amount' ? $value : 0);
                if ($lineDiscount > $lineTotal || ($type === 'percent' && $value > 100)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Mức giảm giá không hợp lệ.']);
                }
                $subtotal += $lineTotal;
                $discount += $lineDiscount;
                $gifts = [];
                foreach ($row['gifts'] ?? [] as $giftRow) {
                    $giftProduct = Product::query()->lockForUpdate()->findOrFail($giftRow['product_id']);
                    $giftVariant = null;
                    if (!empty($giftRow['variant_id'])) $giftVariant = ProductVariant::query()->lockForUpdate()->where('product_id', $giftProduct->id)->where('is_active', true)->findOrFail($giftRow['variant_id']);
                    $giftRequiresImei = $giftProduct->product_type === 'imei' || (bool) $giftProduct->manage_stock_by_serial;
                    $giftImei = null;
                    $giftQuantity = (int) $giftRow['quantity'];
                    $giftConversionFactor = $giftRequiresImei ? 1 : max(1, (int) ($giftRow['conversion_factor'] ?? 1));
                    if ($giftRequiresImei) {
                        if ($giftQuantity !== 1 || empty($giftRow['imei_id'])) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Quà tặng IMEI cần chọn đúng một thiết bị.']);
                        $giftImei = ProductImei::query()->lockForUpdate()->where('product_id', $giftProduct->id)->where('status', ProductImei::STATUS_IN_STOCK)->findOrFail($giftRow['imei_id']);
                        if ($giftVariant && (int) $giftImei->variant_id !== (int) $giftVariant->id) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'IMEI quà tặng không thuộc biến thể đã chọn.']);
                        if (!$giftVariant && $giftImei->variant_id) $giftVariant = ProductVariant::query()->whereKey($giftImei->variant_id)->first();
                        if (collect($newItems)->contains(function ($existing) use ($giftImei) { return (int) ($existing['imei']?->id ?? 0) === (int) $giftImei->id || collect($existing['gifts'])->contains(fn ($gift) => (int) ($gift['imei']?->id ?? 0) === (int) $giftImei->id); }) || collect($gifts)->contains(fn ($existing) => (int) ($existing['imei']?->id ?? 0) === (int) $giftImei->id) || ($imei && (int) $imei->id === (int) $giftImei->id)) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Không thể gán cùng một IMEI cho nhiều dòng hoặc quà tặng.']);
                        $imeiProductIds->push($giftProduct->id);
                    } elseif (!empty($giftRow['imei_id'])) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'IMEI quà tặng không khớp với loại sản phẩm.']);
                    if (!$giftRequiresImei && $giftProduct->variants()->where('is_active', true)->exists() && !$giftVariant) throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Vui lòng chọn biến thể cho quà tặng ' . $giftProduct->name . '.']);
                    $gifts[] = ['product' => $giftProduct, 'variant' => $giftVariant, 'quantity' => $giftQuantity, 'baseQuantity' => $giftQuantity * $giftConversionFactor, 'conversionFactor' => $giftConversionFactor, 'imei' => $giftImei];
                }
                $warrantyDays = max(0, min(3650, (int) ($row['warranty_days'] ?? ($product->warranty_days ?? 0))));
                $warranty_note = filled($row['warranty_note'] ?? null) ? trim($row['warranty_note']) : null;
                // Thông tin đăng nhập máy: có gửi khóa thì ghi đè (rỗng = xóa); không gửi thì giữ nguyên giá trị đã lưu ở lần bán.
                $credentialKeys = ['device_screen_password', 'device_account_email', 'device_account_password', 'device_screen_lock_type', 'device_screen_pattern'];
                $credentials = [];
                foreach ($credentialKeys as $credentialKey) {
                    if (array_key_exists($credentialKey, $row)) {
                        $credentials[$credentialKey] = filled($row[$credentialKey]) ? trim((string) $row[$credentialKey]) : null;
                    }
                }
                $note = filled($row['note'] ?? null) ? trim($row['note']) : null;
                $unitId = $row['unit_id'] ?? $product->unit_id;
                $unitName = filled($row['unit_name'] ?? null) ? trim($row['unit_name']) : ($product->unit?->short_name ?: $product->unit?->name);
                $unitCost = (float) ($imei?->cost_price ?? $variant?->cost_price ?? $product->cost_price ?? 0);
                // Sản phẩm cũ (IMEI nhập là hàng cũ) mặc định không chịu VAT, trừ khi cửa hàng bật tính VAT cho hàng cũ.
                $vatApplied = (! ($imei?->is_used) || filter_var(setting('pos_vat_used_enabled', false), FILTER_VALIDATE_BOOLEAN)) && filter_var($row['apply_vat'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $newItems[] = compact('product', 'variant', 'quantity', 'baseQuantity', 'conversionFactor', 'unitId', 'unitName', 'price', 'unitCost', 'type', 'value', 'lineDiscount', 'lineTotal', 'imei', 'gifts', 'warrantyDays', 'warranty_note', 'credentials', 'note', 'vatApplied');
            }

            $oldStockDelta = [];
            $oldSoldDelta = [];
            foreach ($sale->items as $item) {
                if (! $item->product_imei_id) {
                    app(StockBatchAllocator::class)->restore($item);
                }
                $oldSoldDelta[$item->product_id] = ($oldSoldDelta[$item->product_id] ?? 0) + (int) $item->quantity;
                if (!$item->product_imei_id) {
                    $key = ($item->variant_id ? 'v' . $item->variant_id : 'p' . $item->product_id);
                    $oldStockDelta[$key] = ($oldStockDelta[$key] ?? 0) + (int) ($item->base_quantity ?: $item->quantity);
                }
                foreach ($item->gifts as $gift) {
                    if (! $gift->product_imei_id) {
                        app(StockBatchAllocator::class)->restore($gift);
                    }
                    $oldSoldDelta[$gift->product_id] = ($oldSoldDelta[$gift->product_id] ?? 0) + (int) $gift->quantity;
                    if (!$gift->product_imei_id) {
                        $giftKey = $gift->variant_id ? 'v' . $gift->variant_id : 'p' . $gift->product_id;
                        $oldStockDelta[$giftKey] = ($oldStockDelta[$giftKey] ?? 0) + (int) ($gift->base_quantity ?: $gift->quantity);
                    }
                }
            }
            $newStockDelta = [];
            $newSoldDelta = [];
            foreach ($newItems as $item) {
                $newSoldDelta[$item['product']->id] = ($newSoldDelta[$item['product']->id] ?? 0) + $item['quantity'];
                if (!$item['imei']) {
                    $key = $item['variant'] ? 'v' . $item['variant']->id : 'p' . $item['product']->id;
                    $newStockDelta[$key] = ($newStockDelta[$key] ?? 0) + $item['baseQuantity'];
                }
                foreach ($item['gifts'] as $gift) {
                    $newSoldDelta[$gift['product']->id] = ($newSoldDelta[$gift['product']->id] ?? 0) + $gift['quantity'];
                    if (!$gift['imei']) {
                        $giftKey = $gift['variant'] ? 'v' . $gift['variant']->id : 'p' . $gift['product']->id;
                        $newStockDelta[$giftKey] = ($newStockDelta[$giftKey] ?? 0) + $gift['baseQuantity'];
                    }
                }
            }
            foreach (array_unique(array_merge(array_keys($oldStockDelta), array_keys($newStockDelta))) as $key) {
                $delta = ($oldStockDelta[$key] ?? 0) - ($newStockDelta[$key] ?? 0);
                if (!$delta) continue;
                $isVariant = str_starts_with($key, 'v');
                $id = (int) substr($key, 1);
                $stockItem = $isVariant ? ProductVariant::query()->lockForUpdate()->findOrFail($id) : Product::query()->lockForUpdate()->findOrFail($id);
                if ($delta < 0 && !filter_var(setting('allow_negative_stock', false), FILTER_VALIDATE_BOOLEAN) && (int) $stockItem->stock < abs($delta)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Tồn kho không đủ cho số lượng mới.']);
                }
                $stockItem->increment('stock', $delta);
                if ($isVariant) Product::query()->whereKey($stockItem->product_id)->increment('stock', $delta);
            }
            foreach (array_unique(array_merge(array_keys($oldSoldDelta), array_keys($newSoldDelta))) as $productId) {
                $soldDelta = ($newSoldDelta[$productId] ?? 0) - ($oldSoldDelta[$productId] ?? 0);
                if ($soldDelta > 0) Product::query()->whereKey($productId)->increment('sold_count', $soldDelta);
                elseif ($soldDelta < 0) Product::query()->whereKey($productId)->update(['sold_count' => DB::raw('GREATEST(0, sold_count - ' . abs($soldDelta) . ')')]);
            }

            $soldAt = $sale->created_at?->copy() ?? now();
            foreach ($newItems as $item) {
                if ($item['imei']) $this->markEditedImeiSold($item['imei'], $soldAt, $item['warrantyDays']);
                foreach ($item['gifts'] as $gift) if ($gift['imei']) $this->markEditedImeiSold($gift['imei'], $soldAt, (int) ($gift['product']->warranty_days ?? 0));
            }
            // Gom thông tin đăng nhập cũ trước khi xóa dòng để giữ lại cho dòng không gửi lên giá trị mới.
            $oldCredentialRows = $sale->items()->get()->filter(fn ($old) => $old->has_device_credentials);
            $oldCredentialsByImei = $oldCredentialRows->filter(fn ($old) => $old->product_imei_id)->keyBy('product_imei_id');
            $oldCredentialsByProduct = $oldCredentialRows->filter(fn ($old) => ! $old->product_imei_id)->groupBy(fn ($old) => $old->product_id . '|' . ($old->variant_id ?? 0));
            $sale->items()->delete();
            foreach ($newItems as $item) {
                $previous = $item['imei']
                    ? $oldCredentialsByImei->get($item['imei']->id)
                    : $oldCredentialsByProduct->get($item['product']->id . '|' . ($item['variant']?->id ?? 0))?->shift();
                $credentialValues = $item['credentials'] + [
                    'device_screen_password' => $previous?->device_screen_password,
                    'device_account_email' => $previous?->device_account_email,
                    'device_account_password' => $previous?->device_account_password,
                    'device_screen_lock_type' => $previous?->device_screen_lock_type,
                    'device_screen_pattern' => $previous?->device_screen_pattern,
                ];
                $saleItem = $sale->items()->create([
                    ...$credentialValues,
                    'product_id' => $item['product']->id,
                    'variant_id' => $item['variant']?->id,
                    'product_imei_id' => $item['imei']?->id,
                    'unit_id' => $item['unitId'],
                    'unit_name' => $item['unitName'],
                    'quantity' => $item['quantity'],
                    'base_quantity' => $item['baseQuantity'],
                    'conversion_factor' => $item['conversionFactor'],
                    'unit_price' => $item['price'],
                    'unit_cost' => $item['unitCost'],
                    'discount_type' => $item['type'],
                    'discount_value' => $item['value'],
                    'warranty_days' => $item['warrantyDays'],
                    'warranty_note' => $item['warranty_note'],
                    'note' => $item['note'],
                    'discount_amount' => $item['lineDiscount'],
                    'has_vat' => ! ($item['imei']?->is_used) && in_array((int) $item['product']->id, $vatProductIds, true),
                    'vat_applied' => $item['vatApplied'],
                    'subtotal' => $item['lineTotal'] - $item['lineDiscount'],
                ]);
                if (! $item['imei']) {
                    $allocation = app(StockBatchAllocator::class)->allocate(
                        $saleItem,
                        (int) $item['product']->id,
                        $item['variant']?->id,
                        (int) $item['baseQuantity'],
                    );
                    if ($allocation['allocated_quantity'] > 0) {
                        $saleItem->update(['unit_cost' => round($allocation['total_cost'] / $item['quantity'], 2)]);
                    }
                }
                foreach ($item['gifts'] as $gift) {
                    $giftLine = $saleItem->gifts()->create([
                        'product_id' => $gift['product']->id,
                        'variant_id' => $gift['variant']?->id,
                        'product_imei_id' => $gift['imei']?->id,
                        'quantity' => $gift['quantity'],
                        'unit_cost' => (float) ($gift['imei']?->cost_price ?? $gift['variant']?->cost_price ?? $gift['product']->cost_price ?? 0),
                        'base_quantity' => $gift['baseQuantity'],
                        'conversion_factor' => $gift['conversionFactor'],
                    ]);
                    if (! $gift['imei']) {
                        $allocation = app(StockBatchAllocator::class)->allocate(
                            $giftLine,
                            (int) $gift['product']->id,
                            $gift['variant']?->id,
                            (int) $gift['baseQuantity'],
                        );
                        if ($allocation['allocated_quantity'] > 0) {
                            $giftLine->update(['unit_cost' => round($allocation['total_cost'] / $gift['quantity'], 2)]);
                        }
                    }
                }
            }
            $imeiProductIds->unique()->each(fn ($id) => app(ImeiStockSynchronizer::class)->sync((int) $id));

            $invoiceDiscountBase = max(0, $subtotal - $discount);
            $invoiceDiscountType = ($data['invoice_discount_type'] ?? 'amount') === 'percent' ? 'percent' : 'amount';
            $invoiceDiscountValue = max(0, (float) ($data['invoice_discount'] ?? 0));
            $invoiceDiscount = $invoiceDiscountType === 'percent'
                ? $invoiceDiscountBase * min(100, $invoiceDiscountValue) / 100
                : min($invoiceDiscountBase, $invoiceDiscountValue);
            $extraFeeType = ($data['extra_fee_type'] ?? 'amount') === 'percent' ? 'percent' : 'amount';
            $extraFeeValue = max(0, (float) ($data['extra_fee'] ?? 0));
            $extraFee = $extraFeeType === 'percent'
                ? round(max(0, $invoiceDiscountBase - $invoiceDiscount) * min(100, $extraFeeValue) / 100)
                : $extraFeeValue;
            $tax = PosVatCalculator::calculate(array_map(fn (array $item) => [
                'price' => $item['price'],
                'quantity' => $item['quantity'],
                'discount_type' => $item['type'],
                'discount_value' => $item['value'],
                'apply_vat' => $item['vatApplied'],
            ], $newItems), $invoiceDiscount, (float) setting('pos_vat_rate', 10));
            $newTotal = max(0, round($subtotal - $discount - $invoiceDiscount + $tax + $extraFee, 2));
            $newDebt = max(0, $newTotal - $paidAmount);
            $newCustomerId = $data['customer_id'] ?? null;
            if ($newCustomerId && (int) $newCustomerId !== (int) $oldCustomerId) {
                Customer::query()->findOrFail($newCustomerId)->assertCanTransact();
            }
            if (!$newCustomerId && $paidAmount < $newTotal) {
                throw \Illuminate\Validation\ValidationException::withMessages(['customer_id' => 'Khách lẻ cần thanh toán đủ tiền; hãy chọn khách hàng để ghi nhận công nợ.']);
            }

            $cashReceived = round((float) ($data['cash_received_amount'] ?? ($data['payment_method'] === 'cash' ? $paidAmount : 0)), 2);
            $bankReceived = round((float) ($data['bank_received_amount'] ?? ($data['payment_method'] === 'bank' ? $paidAmount : 0)), 2);

            $sale->update([
                'customer_id' => $newCustomerId,
                'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'invoice_discount' => $invoiceDiscount,
                'tax' => $tax,
                'extra_fee' => $extraFee,
                'grand_total' => $newTotal,
                'paid_amount' => $paidAmount,
                'payment_method' => $data['payment_method'],
                'bank_account' => in_array($data['payment_method'], ['bank', 'mixed'], true) ? ($data['bank_account'] ?? null) : null,
                'cash_received_amount' => $cashReceived,
                'bank_received_amount' => $bankReceived,
                'change_amount' => max(0, $paidAmount - $newTotal),
            ]);

            if ($oldCustomerId || $newCustomerId) {
                $debtEntry = CustomerDebt::query()->where('source_type', Sale::class)->where('source_id', $sale->id)->where('type', 'increase')->first();
                if ($debtEntry) {
                    Customer::query()->whereKey($oldCustomerId)->decrement('debt_balance', $oldDebt);
                    if ($newCustomerId) Customer::query()->whereKey($newCustomerId)->increment('debt_balance', $newDebt);
                    // Không còn nợ thì bỏ dòng ghi nợ, tránh lịch sử công nợ hiện dòng 0 đ.
                    if ($newCustomerId && $newDebt > 0) $debtEntry->update(['customer_id' => $newCustomerId, 'amount' => $newDebt]);
                    else $debtEntry->delete();
                } elseif ($oldDebt > 0 || $newDebt > 0) {
                    if ($oldCustomerId) Customer::query()->whereKey($oldCustomerId)->decrement('debt_balance', $oldDebt);
                    if ($newCustomerId) {
                        Customer::query()->whereKey($newCustomerId)->increment('debt_balance', $newDebt);
                        if ($newDebt > 0) CustomerDebt::query()->create(['customer_id' => $newCustomerId, 'type' => 'increase', 'amount' => $newDebt, 'source_type' => Sale::class, 'source_id' => $sale->id, 'note' => 'Điều chỉnh công nợ hóa đơn ' . $sale->code]);
                    }
                }
            }

            app(\App\Services\CustomerPointService::class)->syncSale($sale, recalculateHistoricalPromotions: true, reason: 'sửa đơn hàng' . $this->totalChangeText($oldInvoiceTotal, $newTotal));

            app(\App\Services\SaleHistoryService::class)->recordEdit($sale, $before, [
                'customer_id' => $newCustomerId,
                'total' => $newTotal,
                'debt' => $newCustomerId ? $newDebt : 0,
                'paid' => min($newTotal, $paidAmount),
                'discount' => (float) $invoiceDiscount,
                'fee' => (float) $extraFee,
                'lines' => array_map(fn (array $item) => [
                    'key' => $item['product']->id . '-' . $item['variant']?->id . '-' . $item['imei']?->id,
                    'name' => $item['product']->name . ($item['imei'] ? ' [' . $item['imei']->imei . ']' : ''),
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'discount' => $item['lineDiscount'],
                ], $newItems),
            ], $editReason);
        });

        return back()->with('success', 'Đã cập nhật hóa đơn.');
    }

    private function totalChangeText(float $old, float $new): string
    {
        if (abs($old - $new) < 0.01) return '';
        $money = fn (float $value) => number_format($value, 0, ',', '.') . ' đ';

        return ' (tổng tiền ' . $money($old) . ' → ' . $money($new) . ')';
    }

    private function markEditedImeiSold(ProductImei $imei, \Illuminate\Support\Carbon $soldAt, int $warrantyDays): void
    {
        $warrantyDays = max(0, min(3650, $warrantyDays));
        $imei->update([
            'status' => ProductImei::STATUS_SOLD,
            'sold_at' => $soldAt,
            'customer_warranty_days' => $warrantyDays,
            'customer_warranty_expires_at' => $warrantyDays > 0 ? $soldAt->copy()->addDays($warrantyDays) : null,
            'customer_warranty_voided_at' => null,
            'customer_warranty_void_reason' => null,
            'customer_warranty_voided_by' => null,
        ]);
    }

    private function saleEditBlockedReason(Sale $sale): ?string
    {
        if ($sale->status !== 'completed') return 'Chỉ có thể sửa hóa đơn đang hoàn thành.';
        // Super Admin được sửa cả hóa đơn đã có lịch sử thu nợ (sổ công nợ được cân lại khi lưu).
        if (auth()->user()?->isSuperAdmin()) return null;
        if (CustomerDebt::query()->where('source_type', Sale::class)->where('source_id', $sale->id)->where('type', 'decrease')->exists()) return 'Hóa đơn đã có lịch sử thu công nợ nên không thể sửa.';
        return null;
    }

    // Danh sách hóa đơn bán hàng
    public function index(Request $request): Response|JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $status = in_array($request->query('status'), ['completed', 'cancelled'], true)
            ? $request->query('status')
            : '';
        $paymentStatus = in_array($request->query('payment_status'), ['paid', 'debt'], true)
            ? $request->query('payment_status')
            : '';
        $dateFrom = (string) $request->query('date_from', '');
        $dateTo = (string) $request->query('date_to', '');
        $sortBy = in_array($request->query('sort_by'), ['code', 'customer', 'user', 'total_amount', 'created_at'], true)
            ? $request->query('sort_by')
            : 'created_at';
        $sortOrder = $request->query('sort_order') === 'asc' ? 'asc' : 'desc';
        $perPage = (int) $request->query('per_page', 10);
        if (!in_array($perPage, [10, 20, 50, 100], true)) $perPage = 10;

        $query = Sale::query()
            ->with([
                'customer',
                'user',
                'items.product.conversionUnit',
                'items.product.variants' => fn ($variants) => $variants->where('is_active', true),
                'items.variant',
                'items.productImei',
                'items.stockBatchAllocations',
                'items.gifts.product',
                'items.gifts.stockBatchAllocations',
                'items.gifts.productImei',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($saleQuery) use ($search): void {
                    $like = '%' . $search . '%';
                    $saleQuery->where('code', 'like', $like)
                        ->orWhereHas('customer', fn ($customer) => $customer
                            ->where('full_name', 'like', $like)
                            ->orWhere('phone', 'like', $like))
                        ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like))
                        ->orWhereHas('items.productImei', fn ($imei) => $imei
                            ->where('imei', 'like', $like)
                            ->orWhere('serial', 'like', $like))
                        ->orWhereHas('items.product', fn ($product) => $product->where('name', 'like', $like));
                });
            })
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($paymentStatus !== '', function ($query) use ($paymentStatus): void {
                $oldDebtPaidSql = "COALESCE((SELECT SUM(customer_debts.amount) FROM customer_debts WHERE customer_debts.source_type = ? AND customer_debts.source_id = sales.id AND customer_debts.type = ? AND customer_debts.note LIKE ?), 0)";
                $operator = $paymentStatus === 'debt' ? '>' : '<=';
                $query->where('sales.status', 'completed')->whereRaw(
                    "sales.grand_total + {$oldDebtPaidSql} - " . Sale::RETURN_CREDIT_SQL . " {$operator} sales.paid_amount + 0.009",
                    [Sale::class, 'decrease', 'Trích tiền thừa hóa đơn%', ...Sale::returnCreditBindings()]
                );
            })
            ->when($dateFrom !== '', fn ($query) => $query->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($query) => $query->whereDate('created_at', '<=', $dateTo));

        $completedQuery = (clone $query)->where('status', 'completed');
        $stats = [
            'totalRevenue' => (float) (clone $completedQuery)->sum('grand_total'),
            'totalOrders' => (clone $query)->count(),
            'totalDebt' => (float) ((clone $completedQuery)
                ->whereRaw('grand_total - paid_amount - ' . Sale::RETURN_CREDIT_SQL . ' > 0', Sale::returnCreditBindings())
                ->selectRaw('COALESCE(SUM(grand_total - paid_amount - ' . Sale::RETURN_CREDIT_SQL . '), 0) as total_debt', Sale::returnCreditBindings())
                ->value('total_debt') ?? 0),
        ];

        match ($sortBy) {
            'code' => $query->orderBy('code', $sortOrder),
            'customer' => $query->orderBy(
                Customer::query()->select('full_name')->whereColumn('customers.id', 'sales.customer_id'),
                $sortOrder
            ),
            'user' => $query->orderBy(
                User::query()->select('name')->whereColumn('users.id', 'sales.user_id'),
                $sortOrder
            ),
            'total_amount' => $query->orderBy('grand_total', $sortOrder),
            default => $query->orderBy('created_at', $sortOrder),
        };

        $sales = $query
            ->withReturnCredit()
            ->withSum(['customerDebtEntries as old_debt_paid' => fn ($debtQuery) => $debtQuery
                ->where('type', 'decrease')
                ->where('note', 'like', 'Trích tiền thừa hóa đơn%')], 'amount')
            ->paginate($perPage)
            ->withQueryString();
        \App\Support\SaleReturns::attach($sales->getCollection());

        $filters = [
            'search' => $search,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'sort_by' => $sortBy,
            'sort_order' => $sortOrder,
            'per_page' => $perPage,
        ];

        if ($request->expectsJson()) {
            return response()->json([
                'sales' => $sales,
                'stats' => $stats,
                'filters' => $filters,
            ]);
        }

        $selectedSale = $request->filled('open_sale')
            ? Sale::query()->with([
                'customer', 'user', 'items.product.conversionUnit',
                'items.product.variants' => fn ($variants) => $variants->where('is_active', true),
                'items.variant',
                'items.productImei', 'items.gifts.product', 'items.gifts.productImei',
            ])->findOrFail((int) $request->query('open_sale'))->withOldDebtPaid()
            : null;
        if ($selectedSale) {
            \App\Support\SaleReturns::attach([$selectedSale]);
        }

        return Inertia::render(
            'Sales/Index',
            [
                'sales' => $sales,
                'selectedSale' => $selectedSale,
                'stats' => $stats,
                'filters' => $filters,
            ]
        );
    }

    // Hiển thị chi tiết đơn hàng
    /** Không còn trang chi tiết riêng: mở modal chi tiết ngay trên danh sách hóa đơn. */
    public function show(Sale $sale): RedirectResponse
    {
        return redirect()->route('sales.index', ['open_sale' => $sale->id]);
    }

    /**
     *  Xử lý Hủy hóa đơn & Hoàn trả tồn kho
     */
    public function cancel(Request $request, Sale $sale)
    {
        // 1. Kiểm tra nếu đơn hàng đã hủy trước đó
        if ($sale->status === 'cancelled') {
            DB::transaction(function () use ($sale): void {
                $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
                $this->reverseCancelledSaleDebt($lockedSale);
                $this->restoreCancelledSaleImeis($sale);
            });

            if ($this->wantsPlainJson($request)) return response()->json(['success' => true]);

            return back()->with('success', 'Hóa đơn đã hủy trước đó, hệ thống đã đồng bộ lại IMEI về kho.');
        }

        // 2. Cập nhật trạng thái & hoàn kho trong Transaction
        DB::transaction(function () use ($request, $sale) {
            // Đảm bảo lấy giá trị từ 'reason' hoặc 'cancel_reason'
            $reason = $request->input('reason') ?? $request->input('cancel_reason');

            $sale = Sale::query()
                ->lockForUpdate()
                ->findOrFail($sale->id);

            if ($sale->status === 'cancelled') {
                $this->reverseCancelledSaleDebt($sale);
                return;
            }

            $total = max(0, (float) $sale->grand_total);
            $debtBeforeCancel = $sale->customer_id
                ? max(0, $total - min($total, max(0, (float) $sale->paid_amount - (float) $sale->change_amount)))
                : 0;
            app(\App\Services\SaleHistoryService::class)->record($sale, 'cancel', [
                'reason' => filled($reason) ? mb_substr(trim($reason), 0, 500) : null,
                'old_total' => $total,
                'new_total' => 0,
                'old_debt' => $debtBeforeCancel,
                'new_debt' => 0,
            ]);

            // Cập nhật thông tin hủy hóa đơn
            $sale->update([
                'status' => 'cancelled',
                'cancel_reason' => $reason,
                'cancelled_at' => now(),
            ]);

            app(\App\Services\CustomerPointService::class)->syncSale($sale, reason: 'hủy hóa đơn' . (filled($reason) ? ' (' . trim($reason) . ')' : ''));

            $this->reverseCancelledSaleDebt($sale);

            // Nạp sản phẩm và IMEI
            $sale->load([
                'items.product',
                'items.variant',
                'items.productImei',
                'items.stockBatchAllocations',
                'items.gifts.product',
                'items.gifts.stockBatchAllocations',
            ]);

            foreach ($sale->items as $item) {
                $this->restoreSaleItemStock($item);
            }
        });

        if ($this->wantsPlainJson($request)) return response()->json(['success' => true]);

        return redirect()->route('sales.index')->with('success', 'Đã hủy hóa đơn thành công!');
    }

    /**
     * Hủy MỘT PHẦN hóa đơn: chọn sản phẩm và số lượng cần hủy (lý do có thể để trống).
     * - Hoàn kho đúng số lượng hủy (IMEI, lô FIFO, số lượng đã bán). Hủy hết số lượng của dòng thì dòng (kèm quà tặng) bị xóa;
     *   hủy bớt thì dòng giảm số lượng và giữ nguyên quà tặng kèm.
     * - Tính lại tạm tính/giảm giá/VAT/tổng tiền; khách đã trả dư thì ghi nhận là tiền thừa phải hoàn.
     * - Điều chỉnh công nợ khách và điểm tích lũy theo tổng mới.
     */
    /** Xem lại mật khẩu/tài khoản máy khách để lại ở dòng hàng (giải mã theo yêu cầu). */
    public function itemCredentials(SaleItem $saleItem): JsonResponse
    {
        abort_unless(\App\Support\DeviceCredentialAccess::allowed(request()->user()), 403);

        return response()->json(\App\Support\DeviceCredentialAccess::payload($saleItem), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function cancelItems(Request $request, Sale $sale)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $fail = fn (string $message) => throw \Illuminate\Validation\ValidationException::withMessages(['sale' => $message]);
        $requested = collect($data['items'])->groupBy('id')->map(fn ($rows) => (int) $rows->sum('quantity'));
        $refund = 0.0;

        DB::transaction(function () use ($sale, $data, $requested, $fail, &$refund): void {
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);

            if ($sale->status !== 'completed') {
                $fail('Chỉ hủy được sản phẩm của hóa đơn đang hoàn thành.');
            }
            if (CustomerDebt::query()->where('source_type', Sale::class)->where('source_id', $sale->id)->where('type', 'decrease')->exists()) {
                $fail('Hóa đơn đã có lịch sử thu công nợ / trích tiền thừa nên không thể hủy một phần. Hãy hủy cả hóa đơn.');
            }

            $lines = SaleItem::query()
                ->where('sale_id', $sale->id)
                ->with(['product', 'variant', 'productImei', 'stockBatchAllocations', 'gifts.product', 'gifts.stockBatchAllocations'])
                ->lockForUpdate()
                ->get();

            $plan = []; // [line, cancelQty, full]
            foreach ($requested as $lineId => $qty) {
                $line = $lines->firstWhere('id', (int) $lineId);
                if (! $line) {
                    $fail('Có sản phẩm không còn trong hóa đơn (có thể đã được hủy). Hãy tải lại và thử lại.');
                }
                if ($qty > (int) $line->quantity) {
                    $fail('Số lượng hủy của "' . ($line->product?->name ?? 'sản phẩm') . '" vượt quá số lượng trong hóa đơn.');
                }
                $plan[] = ['line' => $line, 'qty' => $qty, 'full' => $qty >= (int) $line->quantity];
            }
            if (collect($plan)->every(fn ($row) => $row['full']) && count($plan) >= $lines->count()) {
                $fail('Bạn đã chọn hủy toàn bộ sản phẩm. Hãy dùng chức năng hủy cả hóa đơn.');
            }

            $oldTotal = max(0, (float) $sale->grand_total);
            $oldTax = max(0, (float) $sale->tax);
            $oldChange = max(0, (float) $sale->change_amount);
            $oldDebt = max(0, $oldTotal - min($oldTotal, max(0, (float) $sale->paid_amount - $oldChange)));
            $vatRate = (float) setting('pos_vat_rate', 10);

            $lineDiscount = function (array $row): float {
                $lineTotal = $row['unit_price'] * $row['quantity'];
                $value = max(0, $row['discount_value']);

                return match ($row['discount_type']) {
                    'percent' => $lineTotal * min(100, $value) / 100,
                    'amount' => min($lineTotal, $value),
                    default => 0.0,
                };
            };
            $toRow = fn (SaleItem $row, ?int $quantity = null, ?float $discountValue = null): array => [
                'unit_price' => (float) $row->unit_price,
                'quantity' => $quantity ?? (int) $row->quantity,
                'discount_type' => $row->discount_type,
                'discount_value' => $discountValue ?? (float) $row->discount_value,
                'vat_applied' => (bool) $row->vat_applied,
            ];
            $vatOf = fn (array $rows, float $invoiceDiscount): int => PosVatCalculator::calculate(
                array_map(fn (array $row) => [
                    'price' => $row['unit_price'],
                    'quantity' => $row['quantity'],
                    'discount_type' => $row['discount_type'],
                    'discount_value' => $row['discount_value'],
                    'apply_vat' => $row['vat_applied'],
                ], $rows),
                $invoiceDiscount,
                $vatRate
            );

            $before = $lines->map(fn (SaleItem $row) => $toRow($row))->all();
            $after = [];
            $planById = collect($plan)->keyBy(fn ($row) => $row['line']->id);

            foreach ($lines as $line) {
                $step = $planById->get($line->id);
                if (! $step) {
                    $after[] = $toRow($line);
                    continue;
                }

                $oldQty = (int) $line->quantity;
                $cancelQty = $step['qty'];
                $newQty = $oldQty - $cancelQty;
                $factor = max(1, (int) ($line->conversion_factor ?: 1));
                $baseCancel = $cancelQty * $factor;

                $newDiscountValue = (float) $line->discount_value;
                if (! $step['full'] && $line->discount_type === 'amount' && $oldQty > 0) {
                    $newDiscountValue = round($newDiscountValue * $newQty / $oldQty, 2);
                }
                $oldRow = $toRow($line);
                $newRow = $toRow($line, $newQty, $newDiscountValue);
                $cancelledAmount = (float) $line->subtotal;
                if (! $step['full']) {
                    $cancelledAmount = max(0, round($cancelledAmount - ($newRow['unit_price'] * $newQty - $lineDiscount($newRow)), 2));
                }

                \App\Models\OrderItemCancellation::query()->create([
                    'order_type' => Sale::class,
                    'order_id' => $sale->id,
                    'product_id' => $line->product_id,
                    'product_name' => $line->product?->name ?? 'Sản phẩm đã xóa',
                    'variant_label' => \App\Models\OrderItemCancellation::variantLabel($line->variant),
                    'imeis' => $line->productImei ? array_values(array_filter([$line->productImei->imei])) : null,
                    'quantity' => $cancelQty,
                    'unit_name' => $line->unit_name,
                    'unit_price' => (float) $line->unit_price,
                    'amount' => $cancelledAmount,
                    'meta' => $step['full'] ? ['gifts' => $line->gifts->map(fn ($gift) => [
                        'product_name' => $gift->product?->name,
                        'quantity' => (int) $gift->quantity,
                    ])->values()->all()] : null,
                    'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                    'user_id' => auth()->id(),
                    'cancelled_at' => now(),
                ]);

                if ($step['full']) {
                    $this->restoreSaleItemStock($line); // hoàn cả quà tặng kèm
                    $line->delete();
                    continue;
                }

                // Hủy bớt số lượng: hoàn đúng phần hủy, giữ dòng và quà tặng.
                app(StockBatchAllocator::class)->restorePartial($line, $baseCancel);
                if ($line->variant) {
                    ProductVariant::query()->whereKey($line->variant->id)->increment('stock', $baseCancel);
                }
                if ($line->product) {
                    Product::query()->whereKey($line->product->id)->increment('stock', $baseCancel);
                    $this->decrementSoldCount($line->product, $cancelQty);
                }
                $line->update([
                    'quantity' => $newQty,
                    'base_quantity' => max(0, (int) ($line->base_quantity ?: $oldQty * $factor) - $baseCancel),
                    'discount_value' => $newDiscountValue,
                    'subtotal' => max(0, round($newRow['unit_price'] * $newQty - $lineDiscount($newRow), 2)),
                ]);
                $after[] = $newRow;
            }

            // Tính lại tiền theo các dòng còn lại.
            $subtotal = (float) collect($after)->sum(fn (array $row) => $row['unit_price'] * $row['quantity']);
            $discount = (float) collect($after)->sum(fn (array $row) => $lineDiscount($row));
            $oldBase = max(0, (float) $sale->subtotal - (float) $sale->discount);
            $newBase = max(0, $subtotal - $discount);
            $invoiceDiscount = $oldBase > 0
                ? min($newBase, round((float) $sale->invoice_discount * $newBase / $oldBase, 2))
                : 0.0;

            // VAT: giữ đúng thuế suất đã áp lúc bán bằng cách co giãn theo tỉ lệ trước/sau khi hủy.
            $taxBefore = $vatOf($before, (float) $sale->invoice_discount);
            $taxAfter = $vatOf($after, $invoiceDiscount);
            $tax = $taxBefore > 0 ? (int) round($oldTax * $taxAfter / $taxBefore) : 0;

            $extraFee = max(0, (float) $sale->extra_fee);
            $newTotal = max(0, round($subtotal - $discount - $invoiceDiscount + $tax + $extraFee, 2));
            $paidAmount = max(0, (float) $sale->paid_amount);
            $newChange = max(0, round($paidAmount - $newTotal, 2));
            $newDebt = max(0, round($newTotal - $paidAmount, 2));
            $refund = max(0, $newChange - $oldChange);

            $sale->update([
                'subtotal' => $subtotal,
                'discount' => $discount,
                'invoice_discount' => $invoiceDiscount,
                'tax' => $tax,
                'extra_fee' => $extraFee,
                'grand_total' => $newTotal,
                'change_amount' => $newChange,
            ]);

            // Công nợ khách hàng.
            $debtDelta = round($newDebt - $oldDebt, 2);
            if ($sale->customer_id && abs($debtDelta) > 0.001) {
                $customer = Customer::query()->lockForUpdate()->find($sale->customer_id);
                if ($customer) {
                    $customer->increment('debt_balance', $debtDelta);
                    $debtEntry = CustomerDebt::query()
                        ->where('source_type', Sale::class)
                        ->where('source_id', $sale->id)
                        ->where('type', 'increase')
                        ->first();
                    if ($debtEntry) {
                        $newDebt > 0 ? $debtEntry->update(['amount' => $newDebt]) : $debtEntry->delete();
                    } elseif ($newDebt > 0) {
                        CustomerDebt::query()->create([
                            'customer_id' => $customer->id,
                            'type' => 'increase',
                            'amount' => $newDebt,
                            'source_type' => Sale::class,
                            'source_id' => $sale->id,
                            'note' => 'Điều chỉnh công nợ hóa đơn ' . $sale->code . ' (hủy sản phẩm)',
                        ]);
                    }
                }
            }

            app(\App\Services\CustomerPointService::class)->syncSale($sale, recalculateHistoricalPromotions: true, reason: 'hủy bớt sản phẩm trong đơn' . $this->totalChangeText($oldTotal, $newTotal));

            app(\App\Services\SaleHistoryService::class)->record($sale, 'cancel_items', [
                'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                'changes' => collect($plan)->map(fn (array $step) => 'Hủy ' . ($step['line']->product?->name ?? 'sản phẩm') . ' (SL ' . $step['qty'] . ')')
                    ->when(abs($oldTotal - $newTotal) >= 0.01, fn ($rows) => $rows->push('Tổng tiền: ' . number_format($oldTotal, 0, ',', '.') . ' đ → ' . number_format($newTotal, 0, ',', '.') . ' đ'))
                    ->all(),
                'old_total' => $oldTotal,
                'new_total' => $newTotal,
                'old_debt' => $sale->customer_id ? $oldDebt : 0,
                'new_debt' => $sale->customer_id ? $newDebt : 0,
            ]);
        });

        $message = 'Đã hủy sản phẩm đã chọn khỏi hóa đơn và hoàn kho.';
        if ($refund > 0) {
            $message .= ' Cần hoàn lại cho khách ' . number_format($refund, 0, ',', '.') . ' đ.';
        }

        if ($this->wantsPlainJson($request)) return response()->json(['success' => true, 'message' => $message, 'refund' => $refund]);

        return back()->with('success', $message);
    }

    // Gọi bằng axios (lịch sử hóa đơn trong POS) thì trả JSON, không redirect về trang danh sách nặng.
    private function wantsPlainJson(Request $request): bool
    {
        return $request->expectsJson() && ! $request->header('X-Inertia');
    }

    public function reverseCancelledSaleDebt(Sale $sale): void
    {
        if (! $sale->customer_id) {
            return;
        }

        $note = 'Hoàn tác công nợ do hủy hóa đơn ' . $sale->code;
        if (CustomerDebt::query()
            ->where('source_type', Sale::class)
            ->where('source_id', $sale->id)
            ->where('type', 'decrease')
            ->where('note', $note)
            ->exists()) {
            return;
        }

        $increased = (float) CustomerDebt::query()
            ->where('source_type', Sale::class)
            ->where('source_id', $sale->id)
            ->where('type', 'increase')
            ->sum('amount');
        $decreasedForInvoice = (float) CustomerDebt::query()
            ->where('source_type', Sale::class)
            ->where('source_id', $sale->id)
            ->where('type', 'decrease')
            ->where(function ($query): void {
                $query->whereNull('note')->orWhere('note', 'not like', 'Trích tiền thừa hóa đơn%');
            })
            ->sum('amount');
        $remainingInvoiceDebt = max(0, $increased - $decreasedForInvoice);

        $customer = Customer::query()->lockForUpdate()->find($sale->customer_id);
        if (! $customer) {
            return;
        }

        $amount = min($remainingInvoiceDebt, max(0, (float) $customer->debt_balance));

        CustomerDebt::query()->create([
            'customer_id' => $customer->id,
            'type' => 'decrease',
            'amount' => $amount,
            'source_type' => Sale::class,
            'source_id' => $sale->id,
            'note' => $note,
        ]);
        if ($amount > 0) {
            $customer->decrement('debt_balance', $amount);
        }
    }

    public function restoreSaleItemStock(SaleItem $item): void
    {
        $quantity = max(1, (int) $item->quantity);
        $baseQuantity = max(1, (int) ($item->base_quantity ?: $quantity));

        if ($item->productImei) {
            $imei = ProductImei::query()
                ->lockForUpdate()
                ->find($item->productImei->id);

            if ($imei && ! $this->imeiBelongsToActiveSale($imei, $item->sale)) {
                $imei->update([
                    'status' => ProductImei::STATUS_IN_STOCK,
                    'sold_at' => null,
                ]);

                $this->syncImeiStock($imei);
            }
        } else {
            app(StockBatchAllocator::class)->restore($item);
            if ($item->variant) {
                ProductVariant::query()
                    ->whereKey($item->variant->id)
                    ->increment('stock', $baseQuantity);
            }

            if ($item->product) {
                Product::query()
                    ->whereKey($item->product->id)
                    ->increment('stock', $baseQuantity);
            }
        }

        if ($item->product) {
            $this->decrementSoldCount($item->product, $quantity);
        }

        foreach ($item->gifts as $gift) {
            $giftQuantity = max(1, (int) $gift->quantity);
            $giftBaseQuantity = max(1, (int) ($gift->base_quantity ?: $giftQuantity));

            if (! $gift->product) {
                continue;
            }

            if ($gift->product_imei_id) {
                $giftImei = ProductImei::query()
                    ->lockForUpdate()
                    ->find($gift->product_imei_id);

                if ($giftImei && ! $this->imeiBelongsToActiveSale($giftImei, $item->sale)) {
                    $giftImei->update([
                        'status' => ProductImei::STATUS_IN_STOCK,
                        'sold_at' => null,
                    ]);
                    app(ImeiStockSynchronizer::class)->sync($gift->product);
                }
            } else {
                app(StockBatchAllocator::class)->restore($gift);
                // POS trừ cả tồn biến thể lẫn tồn sản phẩm của quà tặng, nên hoàn cũng phải cộng cả hai.
                if ($gift->variant_id) {
                    ProductVariant::query()
                        ->whereKey($gift->variant_id)
                        ->increment('stock', $giftBaseQuantity);
                }
                Product::query()
                    ->whereKey($gift->product->id)
                    ->increment('stock', $giftBaseQuantity);
            }

            $this->decrementSoldCount($gift->product, $giftQuantity);
        }
    }

    public function restoreCancelledSaleImeis(Sale $sale): void
    {
        $sale->load(['items.productImei']);

        foreach ($sale->items as $item) {
            if (! $item->productImei) {
                continue;
            }

            $imei = ProductImei::query()
                ->lockForUpdate()
                ->find($item->productImei->id);

            if (! $imei || $this->imeiBelongsToActiveSale($imei, $sale)) {
                continue;
            }

            $imei->update([
                'status' => ProductImei::STATUS_IN_STOCK,
                'sold_at' => null,
            ]);

            app(ImeiStockSynchronizer::class)->sync($imei->product_id);
        }

        foreach ($sale->items->flatMap(fn (SaleItem $item) => $item->gifts) as $gift) {
            if (! $gift->product_imei_id) {
                continue;
            }

            $imei = ProductImei::query()->lockForUpdate()->find($gift->product_imei_id);
            if (! $imei || $this->imeiBelongsToActiveSale($imei, $sale)) {
                continue;
            }

            $imei->update(['status' => ProductImei::STATUS_IN_STOCK, 'sold_at' => null]);
            app(ImeiStockSynchronizer::class)->sync($imei->product_id);
        }
    }

    private function imeiBelongsToActiveSale(ProductImei $imei, Sale $currentSale): bool
    {
        return SaleItem::query()
            ->where('product_imei_id', $imei->id)
            ->where('sale_id', '!=', $currentSale->id)
            ->whereHas('sale', function ($query): void {
                $query->where('status', '!=', 'cancelled');
            })
            ->exists();
    }

    private function syncImeiStock(ProductImei $imei): void
    {
        app(ImeiStockSynchronizer::class)->sync($imei->product_id);
    }

    private function decrementSoldCount(Product $product, int $quantity): void
    {
        Product::query()
            ->whereKey($product->id)
            ->update([
                'sold_count' => DB::raw(
                    'CASE WHEN sold_count > ' . $quantity . ' THEN sold_count - ' . $quantity . ' ELSE 0 END'
                ),
            ]);
    }
}
