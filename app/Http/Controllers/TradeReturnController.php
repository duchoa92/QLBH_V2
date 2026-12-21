<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerDebt;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductImeiHistory;
use App\Models\ProductStockBatch;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleItemGift;
use App\Models\TradeAdjustment;
use App\Models\TradeAdjustmentItem;
use App\Models\TradeAdjustmentSettlement;
use App\Services\Stock\ImeiStockSynchronizer;
use App\Services\Stock\StockBatchAllocator;
use App\Support\TradeDeviceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Khách trả / đổi hàng theo đơn đã bán.
 *
 * Luồng: tìm đơn (mã đơn, SĐT/tên khách, IMEI/Serial, tên hàng) → chọn dòng hàng (+ số lượng, tình trạng hàng trả)
 * → xử lý quà tặng kèm → hoàn tiền (có thể trừ phí) hoặc chọn hàng đổi (bù trừ chênh lệch) → kho, IMEI, lô FIFO
 * và số liệu báo cáo được cập nhật trong cùng một giao dịch.
 */
class TradeReturnController extends Controller
{
    /** Tìm đơn bán để trả / đổi, kèm số lượng còn trả được và quà tặng kèm của từng dòng. */
    public function sales(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        $sales = Sale::query()
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) use ($like): void {
                $q->where('code', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('full_name', 'like', $like)->orWhere('phone', 'like', $like))
                    ->orWhereHas('items.product', fn ($p) => $p->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('model', 'like', $like))
                    ->orWhereHas('items.variant', fn ($v) => $v->where('barcode', 'like', $like)->orWhere('sku', 'like', $like))
                    ->orWhereHas('items.productImei', fn ($i) => $i->where('imei', 'like', $like)->orWhere('serial', 'like', $like));
            })
            ->with(['customer:id,full_name,phone', 'items.product:id,name,sku,manage_stock_by_serial,product_type', 'items.variant', 'items.productImei', 'items.gifts.product:id,name,sell_price', 'items.gifts.variant', 'items.gifts.productImei'])
            ->latest('id')->limit(10)->get();

        $itemIds = $sales->flatMap(fn (Sale $s) => $s->items)->pluck('id');
        $returned = TradeAdjustmentItem::query()
            ->whereIn('sale_item_id', $itemIds)
            ->whereHas('adjustment', fn ($a) => $a->where('kind', 'customer_return')->where('stage', '!=', 'rejected'))
            ->selectRaw('sale_item_id, SUM(quantity) as qty')->groupBy('sale_item_id')->pluck('qty', 'sale_item_id');
        $handledGifts = DB::table('trade_adjustment_gifts')->join('trade_adjustments', 'trade_adjustments.id', '=', 'trade_adjustment_gifts.trade_adjustment_id')
            ->where('trade_adjustments.stage', '!=', 'rejected')->pluck('sale_item_gift_id')->flip();

        $customerDebts = Customer::query()->whereIn('id', $sales->pluck('customer_id')->filter()->unique())->pluck('debt_balance', 'id');

        return response()->json($sales->map(function (Sale $sale) use ($returned, $handledGifts, $customerDebts): array {
            return [
                'id' => $sale->id, 'code' => $sale->code, 'created_at' => $sale->created_at, 'grand_total' => (float) $sale->grand_total,
                'paid_amount' => (float) $sale->paid_amount, 'sale_debt' => $this->saleDebtRemaining($sale),
                'customer' => $sale->customer ? ['id' => $sale->customer->id, 'name' => $sale->customer->full_name, 'phone' => $sale->customer->phone, 'debt_balance' => (float) ($customerDebts[$sale->customer_id] ?? 0)] : null,
                'items' => $sale->items->map(function (SaleItem $item) use ($sale, $returned, $handledGifts): array {
                    $hasImei = (bool) $item->product_imei_id;
                    $left = $hasImei
                        ? ($item->productImei?->status === ProductImei::STATUS_SOLD && (int) ($returned[$item->id] ?? 0) === 0 ? 1 : 0)
                        : max(0, (int) $item->quantity - (int) ($returned[$item->id] ?? 0));

                    return [
                        'id' => $item->id, 'product_id' => $item->product_id, 'variant_id' => $item->variant_id,
                        'name' => $item->product?->name, 'sku' => $item->variant?->sku ?: $item->product?->sku,
                        'variant' => $this->variantLabel($item->variant),
                        'quantity' => (int) $item->quantity, 'returnable' => $left, 'unit_name' => $item->unit_name,
                        'unit_paid' => $this->netUnit($item, $sale), 'unit_cost' => (float) ($item->unit_cost ?? $item->productImei?->cost_price ?? $item->product?->cost_price ?? 0),
                        'has_imei' => $hasImei, 'imei_id' => $item->product_imei_id,
                        'imei' => $item->productImei?->imei ?: $item->productImei?->serial, 'imei_status' => $item->productImei?->status,
                        'gifts' => $item->gifts->map(fn (SaleItemGift $g): array => [
                            'id' => $g->id, 'product_id' => $g->product_id, 'name' => $g->product?->name.($g->variant ? ' · '.$this->variantLabel($g->variant) : ''),
                            'quantity' => (int) $g->quantity, 'imei' => $g->productImei?->imei ?: $g->productImei?->serial, 'imei_id' => $g->product_imei_id,
                            'sell_price' => (float) ($g->variant?->sell_price ?: $g->product?->sell_price ?: 0),
                            'handled' => $handledGifts->has($g->id),
                        ])->values(),
                    ];
                })->values(),
            ];
        })->values());
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sale_id' => ['required', 'integer', 'exists:sales,id'],
            'mode' => ['required', 'in:refund,exchange'],
            'reason' => ['nullable', 'string', 'max:2000'], 'note' => ['nullable', 'string', 'max:2000'],
            'fee_amount' => ['nullable', 'numeric', 'min:0'], 'fee_reason' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.sale_item_id' => ['required', 'integer', 'exists:sale_items,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'lines.*.condition' => ['required', 'in:good,defective'],
            'lines.*.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'], // hàng lỗi: chuyển sang bảo hành NCC
            'gifts' => ['nullable', 'array'],
            'gifts.*.sale_item_gift_id' => ['required', 'integer', 'exists:sale_item_gifts,id'],
            'gifts.*.state' => ['required', 'in:returned,damaged'],
            'gifts.*.deduct_amount' => ['nullable', 'numeric', 'min:0'],
            'replacements' => ['nullable', 'array', 'max:50'],
            'replacements.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'replacements.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'replacements.*.product_imei_id' => ['nullable', 'integer', 'exists:product_imeis,id'],
            'replacements.*.quantity' => ['required', 'integer', 'min:1'],
            'replacements.*.unit_price' => ['required', 'numeric', 'min:0'],
            'offset_debt' => ['nullable', 'boolean'],
            'settle' => ['nullable', 'array'],
            'settle.method' => ['required_with:settle', 'in:cash,bank,debt'],
            'settle.amount' => ['required_with:settle', 'numeric', 'min:0'],
        ]);
        if ($data['mode'] === 'exchange' && empty($data['replacements'])) {
            throw ValidationException::withMessages(['replacements' => 'Chọn sản phẩm / IMEI khách nhận đổi.']);
        }

        $doc = DB::transaction(fn (): TradeAdjustment => $this->process($data));

        return back()->with('success', "Đã tạo phiếu {$doc->code}.");
    }

    private function process(array $data): TradeAdjustment
    {
        $sale = Sale::query()->lockForUpdate()->findOrFail($data['sale_id']);
        if ($sale->status === 'cancelled') {
            throw ValidationException::withMessages(['sale_id' => 'Đơn đã hủy, không thể trả / đổi.']);
        }
        $exchange = $data['mode'] === 'exchange';
        $fee = round((float) ($data['fee_amount'] ?? 0), 2);
        $sync = app(ImeiStockSynchronizer::class);
        $touched = [];

        $doc = TradeAdjustment::create([
            'code' => 'GD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)), 'kind' => 'customer_return',
            'party_type' => 'customer', 'party_id' => $sale->customer_id, 'sale_id' => $sale->id,
            'stage' => 'processing', 'resolution' => $exchange ? 'exchange' : 'refund', 'status' => 'open', 'total_amount' => 0,
            'fee_amount' => $fee, 'fee_reason' => $data['fee_reason'] ?? null,
            'reason' => $data['reason'] ?? null, 'note' => $data['note'] ?? null, 'user_id' => auth()->id(), 'report_date' => now()->toDateString(),
        ]);
        if (! $sale->customer_id) {
            throw ValidationException::withMessages(['sale_id' => 'Đơn bán lẻ chưa gắn khách hàng: hãy gắn khách vào đơn trước khi trả / đổi.']);
        }

        $returnedValue = 0.0;
        $costRecovered = 0.0;
        $fullyReturned = [];
        $supplierLines = [];

        foreach ($data['lines'] as $line) {
            $item = SaleItem::query()->lockForUpdate()->with(['product', 'variant'])->findOrFail($line['sale_item_id']);
            if ((int) $item->sale_id !== (int) $sale->id) {
                throw ValidationException::withMessages(['lines' => 'Dòng hàng không thuộc đơn đã chọn.']);
            }
            $qty = (int) $line['quantity'];
            $alreadyReturned = (int) TradeAdjustmentItem::query()->where('sale_item_id', $item->id)
                ->whereHas('adjustment', fn ($a) => $a->where('kind', 'customer_return')->where('stage', '!=', 'rejected')->where('id', '!=', $doc->id))->sum('quantity');
            $imei = null;
            if ($item->product_imei_id) {
                $imei = ProductImei::query()->lockForUpdate()->findOrFail($item->product_imei_id);
                if ($imei->status !== ProductImei::STATUS_SOLD || $alreadyReturned > 0) {
                    throw ValidationException::withMessages(['lines' => ($imei->imei ?: $imei->serial).' không còn ở trạng thái đã bán (đã trả / đổi / đang xử lý).']);
                }
                $qty = 1;
            } elseif ($qty > (int) $item->quantity - $alreadyReturned) {
                throw ValidationException::withMessages(['lines' => ($item->product?->name ?? 'Sản phẩm').": chỉ còn trả được ".((int) $item->quantity - $alreadyReturned).' sản phẩm.']);
            }

            $unitPaid = $this->netUnit($item, $sale);
            $unitCost = (float) ($item->unit_cost ?? $imei?->cost_price ?? $item->product?->cost_price ?? 0);
            $good = $line['condition'] === 'good';
            $factor = max(1, (int) ($item->conversion_factor ?: 1));
            $returnedValue += $unitPaid * $qty;
            if ($good) {
                $costRecovered += $unitCost * $qty;
            }

            $row = $doc->items()->create([
                'product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'product_imei_id' => $imei?->id, 'sale_item_id' => $item->id,
                'quantity' => $qty, 'unit_amount' => $unitPaid, 'line_amount' => round($unitPaid * $qty, 2),
                'serial_number' => $imei ? ($imei->imei ?: $imei->serial) : null, 'imei_status_before' => $imei?->status,
                'return_condition' => $line['condition'], 'unit_cost' => $unitCost,
            ]);

            if ($imei) {
                $imei->update($good ? ['status' => ProductImei::STATUS_IN_STOCK, 'sold_at' => null] : ['status' => TradeDeviceContext::STATUS_DEFECTIVE]);
                $this->history($imei, 'customer_return', $doc, ($good ? 'Khách trả máy (còn bán được)' : 'Khách trả máy lỗi').' · '.$doc->code);
                $touched[$imei->product_id] = true;
                if (! $good && ! empty($line['supplier_id'])) {
                    $supplierLines[] = [$row, $imei, (int) $line['supplier_id'], $qty];
                }
            } else {
                if ($good) {
                    app(StockBatchAllocator::class)->restorePartial($item, $qty * $factor);
                    $this->moveStock((int) $item->product_id, $item->variant_id ? (int) $item->variant_id : null, $qty * $factor);
                } elseif (! empty($line['supplier_id'])) {
                    $supplierLines[] = [$row, null, (int) $line['supplier_id'], $qty];
                }
            }
            $fullyReturned[$item->id] = $imei !== null || ($alreadyReturned + $qty) >= (int) $item->quantity;
        }

        // Quà tặng kèm: dòng hàng đã trả hết thì mỗi quà phải được xác nhận "trả lại" hoặc "hỏng / mất".
        $giftInput = collect($data['gifts'] ?? [])->keyBy('sale_item_gift_id');
        $giftDeduction = 0.0;
        $handledBefore = DB::table('trade_adjustment_gifts')->join('trade_adjustments', 'trade_adjustments.id', '=', 'trade_adjustment_gifts.trade_adjustment_id')
            ->where('trade_adjustments.stage', '!=', 'rejected')->where('trade_adjustments.id', '!=', $doc->id)->pluck('sale_item_gift_id')->flip();
        foreach (array_keys(array_filter($fullyReturned)) as $saleItemId) {
            foreach (SaleItemGift::query()->lockForUpdate()->with(['product', 'variant', 'productImei'])->where('sale_item_id', $saleItemId)->get() as $gift) {
                if ($handledBefore->has($gift->id)) {
                    continue;
                }
                $choice = $giftInput->get($gift->id);
                if (! $choice) {
                    throw ValidationException::withMessages(['gifts' => 'Chọn tình trạng quà tặng kèm: '.($gift->product?->name ?? 'quà').' (trả lại hoặc hỏng / mất).']);
                }
                $gq = (int) $gift->quantity;
                $gCost = (float) ($gift->unit_cost ?? 0);
                $deduct = 0.0;
                if ($choice['state'] === 'returned') {
                    if ($gift->product_imei_id && $gift->productImei) {
                        $gift->productImei->update(['status' => ProductImei::STATUS_IN_STOCK, 'sold_at' => null]);
                        $this->history($gift->productImei, 'customer_return', $doc, 'Khách trả quà tặng kèm · '.$doc->code);
                        $touched[$gift->product_id] = true;
                    } else {
                        $factor = max(1, (int) ($gift->conversion_factor ?: 1));
                        app(StockBatchAllocator::class)->restorePartial($gift, $gq * $factor);
                        $this->moveStock((int) $gift->product_id, $gift->variant_id ? (int) $gift->variant_id : null, $gq * $factor);
                    }
                    $costRecovered += $gCost * $gq;
                } else {
                    $default = (float) ($gift->variant?->sell_price ?: $gift->product?->sell_price ?: 0) * $gq;
                    $deduct = round((float) ($choice['deduct_amount'] ?? $default), 2);
                    $giftDeduction += $deduct;
                }
                DB::table('trade_adjustment_gifts')->insert([
                    'trade_adjustment_id' => $doc->id, 'sale_item_gift_id' => $gift->id, 'product_id' => $gift->product_id, 'variant_id' => $gift->variant_id,
                    'product_imei_id' => $gift->product_imei_id, 'quantity' => $gq, 'unit_cost' => $gCost, 'state' => $choice['state'], 'deduct_amount' => $deduct,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        // Hàng khách nhận đổi.
        $exchangeValue = 0.0;
        $costNew = 0.0;
        if ($exchange) {
            foreach ($data['replacements'] as $rep) {
                $r = $this->deliverReplacement($doc, $rep);
                $exchangeValue += $r['price'];
                $costNew += $r['cost'];
                if (! empty($rep['product_imei_id'])) {
                    $touched[$rep['product_id']] = true;
                }
            }
            // Giữ liên kết "máy đổi" ở dòng hàng trả để bảo hành máy mới vẫn tra ngược về đơn gốc.
            $imeiReps = $doc->replacements()->whereNotNull('product_imei_id')->get()->values();
            foreach ($doc->items()->get()->values() as $i => $it) {
                if ($rep = $imeiReps->get($i)) {
                    $it->update(['replacement_product_id' => $rep->product_id, 'replacement_imei_id' => $rep->product_imei_id, 'replacement_quantity' => 1, 'replacement_serial' => $rep->serial]);
                }
            }
        }

        if ($returnedValue - $fee - $giftDeduction < -0.005 && ! $exchange) {
            throw ValidationException::withMessages(['fee_amount' => 'Phí trừ và tiền quà hỏng vượt giá trị hàng trả.']);
        }

        $net = round($returnedValue - $fee - $giftDeduction - $exchangeValue, 2);
        $total = abs($net);
        $doc->update([
            'returned_amount' => $returnedValue, 'exchange_amount' => $exchangeValue, 'gift_deduction' => $giftDeduction,
            'direction' => $net >= 0 ? 'pay_party' : 'receive_party', 'total_amount' => $total, 'status' => $total > 0 ? 'open' : 'settled',
            'revenue_delta' => round($exchangeValue - $returnedValue + $fee + $giftDeduction, 2),
            'cost_delta' => round($costNew - $costRecovered, 2),
        ]);

        // Hàng lỗi → chuyển sang bảo hành / trả nhà cung cấp để theo dõi tiếp.
        foreach ($supplierLines as [$row, $imei, $supplierId, $qty]) {
            $child = TradeAdjustment::create([
                'code' => 'GD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)), 'kind' => 'supplier_warranty', 'party_type' => 'supplier', 'party_id' => $supplierId,
                'linked_adjustment_id' => $doc->id, 'stage' => 'received', 'status' => 'settled', 'total_amount' => 0, 'reason' => $doc->reason,
                'note' => 'Hàng lỗi khách trả · chuyển NCC từ phiếu '.$doc->code, 'user_id' => auth()->id(),
            ]);
            $child->items()->create(['product_id' => $row->product_id, 'variant_id' => $row->variant_id, 'product_imei_id' => $imei?->id, 'quantity' => $qty,
                'unit_amount' => 0, 'line_amount' => 0, 'serial_number' => $row->serial_number, 'imei_status_before' => $imei?->status]);
            if ($imei) {
                $imei->update(['status' => TradeDeviceContext::STATUS_AT_SUPPLIER]);
                $this->history($imei, 'supplier_warranty_sent', $child, 'Chuyển bảo hành NCC từ phiếu trả '.$doc->code);
            }
        }

        foreach (array_keys($touched) as $productId) {
            $sync->sync((int) $productId);
        }

        $customer = Customer::query()->lockForUpdate()->find($sale->customer_id);
        $offset = 0.0;
        if ($customer && $net > 0.005 && ($data['offset_debt'] ?? true) && (float) $customer->debt_balance > 0) {
            // Khách đang nợ: tiền hoàn được gạch vào công nợ trước, phần còn lại mới trả lại khách.
            $offset = round(min($net, (float) $customer->debt_balance), 2);
            $this->changeDebt($customer, $doc, 'decrease', $offset, "Gạch nợ từ phiếu trả / đổi {$doc->code} (đơn {$sale->code})");
            TradeAdjustmentSettlement::create(['trade_adjustment_id' => $doc->id, 'method' => 'debt', 'amount' => $offset, 'note' => 'Gạch công nợ khách', 'user_id' => auth()->id()]);
        }

        $paid = 0.0;
        if (isset($data['settle'])) {
            $method = $data['settle']['method'];
            if ($method === 'debt' && $net >= 0) {
                throw ValidationException::withMessages(['settle' => 'Hoàn tiền cho khách không dùng "Ghi nợ": công nợ được gạch tự động ở trên.']);
            }
            $paid = min($total - $offset, round((float) $data['settle']['amount'], 2));
            if ($paid > 0) {
                TradeAdjustmentSettlement::create(['trade_adjustment_id' => $doc->id, 'method' => $method, 'amount' => $paid, 'note' => $method === 'debt' ? 'Chênh lệch ghi vào công nợ khách' : 'Quyết toán khi lập phiếu', 'user_id' => auth()->id()]);
                if ($method === 'debt' && $customer) {
                    $this->changeDebt($customer, $doc, 'increase', $paid, "Chênh lệch đổi hàng ghi nợ · phiếu {$doc->code}");
                }
            }
        }
        $settledTotal = min($total, $offset + max(0.0, $paid));
        $settled = $total <= 0.005 || $settledTotal + 0.005 >= $total;
        $doc->update(['settled_amount' => $settledTotal, 'status' => $settled ? 'settled' : 'open'] + ($settled ? ['stage' => 'completed', 'closed_at' => now()] : []));

        return $doc;
    }

    /** Giao hàng đổi: IMEI → đã bán; hàng thường → trừ tồn (biến thể) và lô FIFO. @return array{price: float, cost: float} */
    private function deliverReplacement(TradeAdjustment $doc, array $rep): array
    {
        $product = Product::query()->lockForUpdate()->findOrFail($rep['product_id']);
        $qty = (int) $rep['quantity'];
        $price = (float) $rep['unit_price'];
        $isImei = $product->manage_stock_by_serial || $product->product_type === 'imei';
        $variantId = ! empty($rep['variant_id']) ? (int) $rep['variant_id'] : null;

        if ($isImei) {
            $imei = ! empty($rep['product_imei_id']) ? ProductImei::query()->lockForUpdate()->where('product_id', $product->id)->find($rep['product_imei_id']) : null;
            if (! $imei || $imei->status !== ProductImei::STATUS_IN_STOCK || $qty !== 1) {
                throw ValidationException::withMessages(['replacements' => "{$product->name}: chọn đúng một IMEI / Serial còn trong kho."]);
            }
            $days = max(0, (int) $product->warranty_days);
            $imei->forceFill(['status' => ProductImei::STATUS_SOLD, 'sold_at' => now(), 'customer_warranty_days' => $days,
                'customer_warranty_expires_at' => $days > 0 ? now()->addDays($days) : null])->save();
            $this->history($imei, 'trade_exchange', $doc, 'Giao đổi cho khách theo phiếu '.$doc->code);
            $doc->replacements()->create(['product_id' => $product->id, 'variant_id' => $imei->variant_id, 'product_imei_id' => $imei->id, 'quantity' => 1,
                'unit_price' => $price, 'unit_cost' => (float) $imei->cost_price, 'serial' => $imei->imei ?: $imei->serial]);

            return ['price' => $price, 'cost' => (float) $imei->cost_price];
        }

        $hasVariants = $product->variants()->where('is_active', true)->exists();
        if ($hasVariants && ! $variantId) {
            throw ValidationException::withMessages(['replacements' => "{$product->name}: chọn biến thể khách nhận."]);
        }
        $holder = $variantId ? ProductVariant::query()->lockForUpdate()->where('product_id', $product->id)->findOrFail($variantId) : $product;
        $negative = filter_var(setting('allow_negative_stock', false), FILTER_VALIDATE_BOOLEAN);
        if (! $negative && (int) $holder->stock < $qty) {
            throw ValidationException::withMessages(['replacements' => "Tồn kho {$product->name} không đủ để giao {$qty}."]);
        }
        $cost = $this->consumeBatches($product->id, $variantId, $qty, (float) ($holder->cost_price ?? 0));
        $holder->decrement('stock', $qty);
        if ($variantId) {
            $product->decrement('stock', $qty);
        }
        $doc->replacements()->create(['product_id' => $product->id, 'variant_id' => $variantId, 'quantity' => $qty, 'unit_price' => $price, 'unit_cost' => round($cost / max(1, $qty), 2)]);

        return ['price' => $price * $qty, 'cost' => $cost];
    }

    /** Trừ lô FIFO của sản phẩm/biến thể, trả về tổng giá vốn (phần chưa có lô tính theo giá vốn hiện tại). */
    private function consumeBatches(int $productId, ?int $variantId, int $qty, float $fallbackUnitCost): float
    {
        $allocator = app(StockBatchAllocator::class);
        $allocator->ensureCoverage($productId, $variantId);
        $remaining = $qty;
        $total = 0.0;
        $batches = ProductStockBatch::query()->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->where('remaining_quantity', '>', 0)->orderBy('imported_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (int) $batch->remaining_quantity);
            $batch->decrement('remaining_quantity', $take);
            $total += $take * (float) $batch->cost_price;
            $remaining -= $take;
        }

        return round($total + $remaining * $fallbackUnitCost, 2);
    }

    /** Cộng tồn cột stock (biến thể + sản phẩm) cho hàng không IMEI nhận lại. */
    private function moveStock(int $productId, ?int $variantId, int $baseQty): void
    {
        if ($variantId) {
            ProductVariant::query()->lockForUpdate()->whereKey($variantId)->increment('stock', $baseQty);
        }
        Product::withTrashed()->lockForUpdate()->whereKey($productId)->increment('stock', $baseQty);
    }

    /** Công nợ còn lại của riêng đơn này (đã tính các lần thu nợ trước đó). */
    private function saleDebtRemaining(Sale $sale): float
    {
        $base = CustomerDebt::query()->where('source_type', Sale::class)->where('source_id', $sale->id);
        $increase = (float) (clone $base)->where('type', 'increase')->sum('amount');
        $decrease = (float) (clone $base)->where('type', 'decrease')
            ->where(fn ($q) => $q->whereNull('note')->orWhere('note', 'not like', 'Trích tiền thừa hóa đơn%'))->sum('amount');

        return round(max(0, $increase - $decrease), 2);
    }

    /** Ghi một dòng công nợ và cập nhật số dư của khách. */
    private function changeDebt(Customer $customer, TradeAdjustment $doc, string $type, float $amount, string $note): void
    {
        $before = (float) $customer->debt_balance;
        $after = $type === 'decrease' ? max(0.0, $before - $amount) : $before + $amount;
        CustomerDebt::query()->create([
            'customer_id' => $customer->id, 'type' => $type, 'amount' => $amount, 'source_type' => TradeAdjustment::class, 'source_id' => $doc->id,
            'note' => $note, 'debt_before' => round($before, 2), 'debt_after' => round($after, 2), 'user_id' => auth()->id(),
        ]);
        $customer->forceFill(['debt_balance' => $after])->save();
    }

    /** Giá khách thực trả cho 1 đơn vị: đã trừ giảm giá dòng và phần giảm giá cả hóa đơn chia theo tỉ lệ. */
    private function netUnit(SaleItem $item, Sale $sale): float
    {
        $qty = max(1, (int) $item->quantity);
        $base = max(0.0, (float) $sale->subtotal - (float) $sale->discount);
        $ratio = $base > 0 ? min(1.0, (float) $sale->invoice_discount / $base) : 0.0;

        return round(((float) $item->subtotal / $qty) * (1 - $ratio), 2);
    }

    private function variantLabel(?ProductVariant $variant): ?string
    {
        return $variant?->attributes ? collect($variant->attributes)->filter(fn ($v) => is_scalar($v) && $v !== '')->implode(' · ') : null;
    }

    private function history(ProductImei $imei, string $type, TradeAdjustment $doc, string $note): void
    {
        ProductImeiHistory::create([
            'product_imei_id' => $imei->id, 'imei' => $imei->imei ?: $imei->serial, 'type' => $type,
            'reference_type' => TradeAdjustment::class, 'reference_id' => $doc->id,
            'cost_price' => $imei->cost_price, 'sell_price' => $imei->sell_price,
            'meta' => ['trade_code' => $doc->code, 'kind' => $doc->kind], 'note' => $note, 'happened_at' => now(),
        ]);
    }
}
