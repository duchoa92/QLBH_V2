<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductImeiHistory;
use App\Models\ProductStockBatch;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\TradeAdjustment;
use App\Models\TradeAdjustmentItem;
use App\Models\TradeAdjustmentSettlement;
use App\Services\Stock\ImeiStockSynchronizer;
use App\Services\Stock\StockBatchAllocator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Vay / mượn hàng giữa cửa hàng và đối tác.
 *
 *  - borrow (mình vay): hàng VÀO kho như nhập hàng (IMEI, lô, giá vốn); mình nợ đối tác.
 *  - lend (mình cho vay): hàng RA kho (đúng IMEI / lô FIFO); đối tác nợ mình.
 *
 * Không ghi doanh thu, không ghi chi phí: đây là nợ hàng. Hàng vay bán ra tính lãi theo giá vốn như bình thường.
 * Chỉ phần chênh lệch giữa giá trị được trừ nợ và giá vốn hàng xuất đi mới vào lợi nhuận (cost_delta).
 * Dòng hàng lập theo luồng này luôn có unit_cost; quyết toán bằng hàng luôn có goods_cost.
 */
class TradeLoanService
{
    public function create(array $data): TradeAdjustment
    {
        return DB::transaction(function () use ($data): TradeAdjustment {
            $kind = $data['kind'];
            if ($data['party_type'] === 'supplier') {
                $partyId = Supplier::query()->findOrFail($data['party_id'] ?? 0)->id;
            } else {
                $partyId = null;
            }

            $doc = TradeAdjustment::create([
                'code' => 'VM-'.now()->format('ymd').'-'.strtoupper(Str::random(5)), 'kind' => $kind,
                'party_type' => $data['party_type'], 'party_id' => $partyId, 'party_name' => $partyId ? null : trim((string) $data['party_name']),
                'stage' => 'processing', 'status' => 'open', 'direction' => $kind === 'borrow' ? 'pay_party' : 'receive_party',
                'total_amount' => 0, 'due_date' => $data['due_date'] ?? null, 'note' => $data['note'] ?? null, 'user_id' => auth()->id(),
            ]);

            $total = 0.0;
            $seen = [];
            foreach ($data['items'] as $line) {
                $product = $this->product((int) $line['product_id']);
                $variantId = $this->variantId($product, $line['variant_id'] ?? null);
                $unit = round((float) $line['unit_amount'], 2);

                if ($this->isImei($product)) {
                    if ($kind === 'borrow') {
                        $codes = $this->codes($line['codes'] ?? [], $product, $seen);
                        foreach ($codes as $code) {
                            $item = $doc->items()->create($this->itemRow($product, $variantId, 1, $unit, $unit));
                            $this->receiveImei($doc, $item, $product, $variantId, $code, $unit, (float) ($line['sell_price'] ?? 0), $partyId);
                            $total += $unit;
                        }
                    } else {
                        foreach ($this->pickImeis($product, $line['imei_ids'] ?? []) as $imei) {
                            $this->sendImei($doc, $imei, 'loan_lend_out', 'Cho mượn');
                            $doc->items()->create($this->itemRow($product, $imei->variant_id, 1, $unit, (float) $imei->cost_price) + [
                                'product_imei_id' => $imei->id, 'serial_number' => $imei->imei ?: $imei->serial,
                                'imei_status_before' => ProductImei::STATUS_IN_STOCK,
                            ]);
                            $total += $unit;
                        }
                    }
                    app(ImeiStockSynchronizer::class)->sync($product->id);

                    continue;
                }

                $qty = (int) ($line['quantity'] ?? 0);
                if ($qty < 1) {
                    throw ValidationException::withMessages(['items' => "Nhập số lượng cho {$product->name}."]);
                }
                if ($kind === 'borrow') {
                    $batch = $this->addStock($product, $variantId, $qty, $unit, (float) ($line['sell_price'] ?? 0));
                    $doc->items()->create($this->itemRow($product, $variantId, $qty, $unit, $unit) + ['stock_batch_id' => $batch->id]);
                } else {
                    [$cost, $batches] = $this->takeStock($product, $variantId, $qty);
                    $doc->items()->create($this->itemRow($product, $variantId, $qty, $unit, round($cost / $qty, 2)) + ['batches' => json_encode($batches)]);
                }
                $total += $unit * $qty;
            }

            if ($total <= 0) {
                throw ValidationException::withMessages(['items' => 'Giá trị hàng vay / mượn phải lớn hơn 0 để theo dõi việc trả.']);
            }
            $doc->update(['total_amount' => $total]);

            return $doc;
        });
    }

    /** Trả nợ vay / thu hồi hàng cho mượn: bằng tiền (cash, bank) hoặc bằng hàng (product). */
    public function settle(TradeAdjustment $trade, array $data): void
    {
        DB::transaction(function () use ($trade, $data): void {
            $doc = $this->lockLoan($trade->id);
            $due = round((float) $doc->total_amount - (float) $doc->settled_amount, 2);
            $amount = round((float) $data['amount'], 2);
            if ($due <= 0) {
                throw ValidationException::withMessages(['amount' => 'Phiếu đã trả đủ.']);
            }
            if ($amount <= 0 || $amount > $due + 0.005) {
                throw ValidationException::withMessages(['amount' => 'Số trừ nợ phải lớn hơn 0 và không vượt '.number_format($due, 0, ',', '.').'đ.']);
            }

            $base = ['trade_adjustment_id' => $doc->id, 'method' => $data['method'], 'note' => $data['note'] ?? null, 'user_id' => auth()->id()];
            // Cho mượn: phần giá vốn của số nợ được trả này (hàng đã ra kho từ lúc lập phiếu).
            $lentShare = 0.0;
            if ($doc->kind === 'lend') {
                $items = $doc->items()->get();
                $lentCost = (float) $items->sum(fn ($i) => (float) ($i->unit_cost ?? $i->unit_amount) * (int) $i->quantity);
                $lentShare = $lentCost * $amount / (float) $doc->total_amount;
            }
            $delta = 0.0;

            if ($data['method'] !== 'product') {
                $this->record($base + ['amount' => $amount]);
                $delta = $doc->kind === 'lend' ? $lentShare - $amount : 0.0;
            } else {
                $product = $this->product((int) ($data['product_id'] ?? 0));
                $variantId = $this->variantId($product, $data['variant_id'] ?? null);

                if ($doc->kind === 'borrow') {
                    // Trả hàng cho đối tác: xuất đúng máy / lô đang có trong kho.
                    if ($this->isImei($product)) {
                        $imeis = $this->pickImeis($product, $data['imei_ids'] ?? []);
                        $left = $amount;
                        foreach ($imeis as $index => $imei) {
                            $share = $index === count($imeis) - 1 ? $left : round($amount / count($imeis), 2);
                            $left = round($left - $share, 2);
                            $this->sendImei($doc, $imei, 'loan_return_out', 'Trả hàng đã vay');
                            $this->record($base + ['amount' => $share, 'product_id' => $product->id, 'variant_id' => $imei->variant_id, 'product_imei_id' => $imei->id, 'quantity' => 1, 'goods_cost' => (float) $imei->cost_price]);
                            $delta += (float) $imei->cost_price - $share;
                        }
                        app(ImeiStockSynchronizer::class)->sync($product->id);
                    } else {
                        $qty = (int) ($data['quantity'] ?? 0);
                        if ($qty < 1) {
                            throw ValidationException::withMessages(['quantity' => 'Nhập số lượng trả.']);
                        }
                        [$cost, $batches] = $this->takeStock($product, $variantId, $qty);
                        $this->record($base + ['amount' => $amount, 'product_id' => $product->id, 'variant_id' => $variantId, 'quantity' => $qty, 'goods_cost' => $cost, 'batches' => json_encode($batches)]);
                        $delta = $cost - $amount;
                    }
                } else {
                    // Đối tác trả hàng cho mình: nhập kho với giá vốn = giá trị được trừ nợ.
                    if ($this->isImei($product)) {
                        $seen = [];
                        $codes = $this->codes($data['codes'] ?? [], $product, $seen);
                        $left = $amount;
                        foreach ($codes as $index => $code) {
                            $share = $index === count($codes) - 1 ? $left : round($amount / count($codes), 2);
                            $left = round($left - $share, 2);
                            $row = $this->record($base + ['amount' => $share, 'product_id' => $product->id, 'variant_id' => $variantId, 'quantity' => 1, 'goods_cost' => $share]);
                            $this->receiveImei($doc, $row, $product, $variantId, $code, $share, 0, $doc->party_type === 'supplier' ? $doc->party_id : null);
                        }
                        app(ImeiStockSynchronizer::class)->sync($product->id);
                    } else {
                        $qty = (int) ($data['quantity'] ?? 0);
                        if ($qty < 1) {
                            throw ValidationException::withMessages(['quantity' => 'Nhập số lượng nhận lại.']);
                        }
                        $batch = $this->addStock($product, $variantId, $qty, round($amount / $qty, 2), 0);
                        $this->record($base + ['amount' => $amount, 'product_id' => $product->id, 'variant_id' => $variantId, 'quantity' => $qty, 'goods_cost' => $amount, 'stock_batch_id' => $batch->id]);
                    }
                    $delta = $lentShare - $amount;
                }
            }

            $settled = min((float) $doc->total_amount, round((float) $doc->settled_amount + $amount, 2));
            $done = $settled + 0.005 >= (float) $doc->total_amount;
            $changes = [
                'settled_amount' => $settled, 'status' => $done ? 'settled' : 'open',
                'stage' => $done ? 'completed' : 'processing', 'closed_at' => $done ? now() : null,
            ];
            if (abs($delta) > 0.005) {
                $changes['cost_delta'] = round((float) $doc->cost_delta + $delta, 2);
                $changes['report_date'] = now()->toDateString();
            }
            $doc->update($changes);
        });
    }

    /** Phiếu mượn cũ chỉ cộng số tồn: bổ sung IMEI cho từng máy để bán được ở POS. */
    public function addMissingImeis(TradeAdjustment $trade, int $itemId, array $codes, ?int $chosenVariantId = null): void
    {
        DB::transaction(function () use ($trade, $itemId, $codes, $chosenVariantId): void {
            $doc = $this->lockLoan($trade->id);
            if ($doc->kind !== 'borrow') {
                throw ValidationException::withMessages(['codes' => 'Chỉ áp dụng cho phiếu mượn hàng.']);
            }
            $item = $doc->items()->whereNull('product_imei_id')->findOrFail($itemId);
            $product = $this->product((int) $item->product_id);
            if (! $this->isImei($product)) {
                throw ValidationException::withMessages(['codes' => "{$product->name} không quản lý theo IMEI."]);
            }
            $seen = [];
            $codes = $this->codes($codes, $product, $seen);
            if (count($codes) > (int) $item->quantity) {
                throw ValidationException::withMessages(['codes' => "Dòng này chỉ còn thiếu {$item->quantity} IMEI."]);
            }
            $variantId = $this->variantId($product, $item->variant_id ?: $chosenVariantId);
            $unit = (float) $item->unit_amount;
            $remaining = (int) $item->quantity - count($codes);
            foreach ($codes as $code) {
                $row = $doc->items()->create($this->itemRow($product, $variantId, 1, $unit, $unit));
                $this->receiveImei($doc, $row, $product, $variantId, $code, $unit, 0, $doc->party_type === 'supplier' ? $doc->party_id : null);
            }
            // Phần còn thiếu giữ nguyên biến thể cũ (chưa biết), lần bổ sung sau chọn tiếp.
            $remaining > 0 ? $item->update(['quantity' => $remaining, 'line_amount' => $remaining * $unit]) : $item->delete();
            // Đồng bộ lại tồn theo số IMEI thật (bỏ phần số lượng đã cộng "khống" trước đây).
            app(ImeiStockSynchronizer::class)->sync($product->id);
        });
    }

    /**
     * Xóa phiếu: hoàn tác phần kho do luồng này tạo ra. Trả về true nếu là dòng / quyết toán đã được xử lý ở đây.
     * Gọi bên trong transaction của chức năng dọn dữ liệu.
     */
    public function reverse(TradeAdjustment $doc): void
    {
        $sync = [];
        // Quyết toán bằng hàng trước (mới nhất trước), rồi mới đến hàng lúc lập phiếu.
        foreach ($doc->settlements()->whereNotNull('goods_cost')->orderByDesc('id')->get() as $row) {
            if ($doc->kind === 'borrow') {
                $this->putBack($row->product_imei_id, $row->batches, (int) $row->product_id, $row->variant_id, (int) $row->quantity, $sync);
            } else {
                $this->removeReceived($doc, $row->product_imei_id, $row->stock_batch_id, (int) $row->product_id, $row->variant_id, (int) $row->quantity, null, $sync);
            }
        }
        foreach ($doc->items()->whereNotNull('unit_cost')->get() as $item) {
            if ($doc->kind === 'borrow') {
                $this->removeReceived($doc, $item->product_imei_id, $item->stock_batch_id, (int) $item->product_id, $item->variant_id, (int) $item->quantity, $item->imei_status_before, $sync);
            } else {
                $this->putBack($item->product_imei_id, $item->batches, (int) $item->product_id, $item->variant_id, (int) $item->quantity, $sync);
                if ($item->product_imei_id) {
                    // Nhận lại hàng có thể đã ghi giá vốn khác: trả về giá vốn lúc cho mượn.
                    ProductImei::withTrashed()->whereKey($item->product_imei_id)->update(['cost_price' => $item->unit_cost]);
                }
            }
        }
        foreach (array_keys($sync) as $productId) {
            app(ImeiStockSynchronizer::class)->sync($productId);
        }
    }

    /* ------------------------------------------------------------------ Kho */

    private function putBack(?int $imeiId, ?string $batches, int $productId, ?int $variantId, int $qty, array &$sync): void
    {
        if ($imeiId) {
            ProductImei::withTrashed()->lockForUpdate()->find($imeiId)?->update(['status' => ProductImei::STATUS_IN_STOCK, 'sold_at' => null]);
            $sync[$productId] = true;

            return;
        }
        foreach (json_decode((string) $batches, true) ?: [] as $row) {
            ProductStockBatch::query()->whereKey($row['id'])->lockForUpdate()->increment('remaining_quantity', $row['qty']);
        }
        $this->changeColumn($productId, $variantId, $qty);
    }

    private function removeReceived(TradeAdjustment $doc, ?int $imeiId, ?int $batchId, int $productId, ?int $variantId, int $qty, ?string $statusBefore, array &$sync): void
    {
        if ($imeiId) {
            $imei = ProductImei::withTrashed()->lockForUpdate()->find($imeiId);
            if (! $imei) {
                return;
            }
            if ($imei->status !== ProductImei::STATUS_IN_STOCK) {
                throw ValidationException::withMessages(['trade' => 'Không xóa được: máy '.($imei->imei ?: $imei->serial).' nhận từ phiếu này đã bán / đã xuất.']);
            }
            // Máy đã có lịch sử từ trước (vd. chính máy cho mượn nay nhận lại) thì không được xóa.
            $lentHere = $doc->kind === 'lend' && $doc->items()->where('product_imei_id', $imei->id)->exists();
            $hasPast = ProductImeiHistory::query()->where('product_imei_id', $imei->id)
                ->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', TradeAdjustment::class)->orWhere('reference_id', '!=', $doc->id))->exists();
            if ($statusBefore || $lentHere || $hasPast) {
                $imei->update(['status' => $statusBefore ?: ProductImei::STATUS_SOLD]);
            } else {
                ProductImeiHistory::query()->where('product_imei_id', $imei->id)->delete();
                $imei->forceDelete();
            }
            $sync[$productId] = true;

            return;
        }
        if (! $batchId) {
            return;
        }
        $batch = ProductStockBatch::query()->lockForUpdate()->find($batchId);
        if (! $batch || (int) $batch->remaining_quantity < $qty) {
            throw ValidationException::withMessages(['trade' => 'Không xóa được: hàng nhận từ phiếu này đã bán / đã xuất một phần.']);
        }
        $batch->delete();
        $this->changeColumn($productId, $variantId, -$qty);
    }

    private function changeColumn(int $productId, ?int $variantId, int $delta): void
    {
        if ($variantId) {
            ProductVariant::query()->whereKey($variantId)->increment('stock', $delta);
        }
        Product::withTrashed()->whereKey($productId)->increment('stock', $delta);
    }

    private function addStock(Product $product, ?int $variantId, int $qty, float $cost, float $sell): ProductStockBatch
    {
        app(StockBatchAllocator::class)->ensureCoverage($product->id, $variantId);
        $holder = $variantId ? ProductVariant::query()->lockForUpdate()->findOrFail($variantId) : $product->fresh();
        $batch = ProductStockBatch::create([
            'product_id' => $product->id, 'variant_id' => $variantId, 'initial_quantity' => $qty, 'remaining_quantity' => $qty,
            'cost_price' => $cost, 'sell_price' => $sell > 0 ? $sell : (float) ($holder->sell_price ?? 0),
            'imported_at' => now()->toDateString(), 'is_opening_balance' => false,
        ]);
        $this->changeColumn($product->id, $variantId, $qty);

        return $batch;
    }

    /** @return array{0: float, 1: array<int, array{id: int, qty: int}>} tổng giá vốn xuất và các lô đã lấy */
    private function takeStock(Product $product, ?int $variantId, int $qty): array
    {
        app(StockBatchAllocator::class)->ensureCoverage($product->id, $variantId);
        $holder = $variantId
            ? ProductVariant::query()->lockForUpdate()->findOrFail($variantId)
            : Product::query()->lockForUpdate()->findOrFail($product->id);
        if ((int) $holder->stock < $qty) {
            throw ValidationException::withMessages(['quantity' => "Tồn kho {$product->name} chỉ còn {$holder->stock}, không đủ {$qty}."]);
        }
        $remaining = $qty;
        $cost = 0.0;
        $used = [];
        $batches = ProductStockBatch::query()->where('product_id', $product->id)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->where('remaining_quantity', '>', 0)->orderBy('imported_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (int) $batch->remaining_quantity);
            $batch->decrement('remaining_quantity', $take);
            $used[] = ['id' => $batch->id, 'qty' => $take];
            $cost += $take * (float) $batch->cost_price;
            $remaining -= $take;
        }
        if ($remaining > 0) {
            throw ValidationException::withMessages(['quantity' => "Tồn theo lô của {$product->name} không đủ."]);
        }
        $this->changeColumn($product->id, $variantId, -$qty);

        return [round($cost, 2), $used];
    }

    /** Nhập một máy theo IMEI (giống phiếu nhập): máy cũ đã từng bán / trả đi thì dùng lại bản ghi. */
    private function receiveImei(TradeAdjustment $doc, TradeAdjustmentItem|TradeAdjustmentSettlement $row, Product $product, ?int $variantId, string $code, float $cost, float $sell, ?int $supplierId): void
    {
        $imei = ProductImei::withTrashed()->lockForUpdate()->where(fn ($q) => $q->where('imei', $code)->orWhere('serial', $code))->first();
        if ($imei && ! $imei->trashed() && ! in_array($imei->status, [ProductImei::STATUS_SOLD, 'supplier_returned'], true)) {
            throw ValidationException::withMessages(['items' => "IMEI {$code} đang có trong hệ thống, không nhập trùng được."]);
        }
        if ($imei && (int) $imei->product_id !== (int) $product->id) {
            throw ValidationException::withMessages(['items' => "IMEI {$code} đã thuộc sản phẩm khác."]);
        }
        $before = $imei && ! $imei->trashed() ? $imei->status : null;
        $attributes = [
            'product_id' => $product->id, 'variant_id' => $variantId, 'supplier_id' => $supplierId,
            'cost_price' => $cost, 'sell_price' => $sell > 0 ? $sell : (float) ($product->sell_price ?? 0),
            'status' => ProductImei::STATUS_IN_STOCK, 'sold_at' => null, 'imported_at' => now(),
        ];
        if ($imei) {
            if ($imei->trashed()) {
                $imei->restore();
            }
            $imei->update($attributes);
        } else {
            $imei = ProductImei::create($attributes + ['imei' => $code]);
        }
        $changes = ['product_imei_id' => $imei->id];
        if ($row instanceof TradeAdjustmentItem) {
            $changes += ['serial_number' => $code, 'imei_status_before' => $before];
        }
        $row->update($changes);
        $this->history($imei, $doc->kind === 'borrow' ? 'loan_borrow_in' : 'loan_return_in', $doc, ($doc->kind === 'borrow' ? 'Vay / mượn nhập kho' : 'Nhận lại hàng cho mượn').' · '.$doc->code);
    }

    private function sendImei(TradeAdjustment $doc, ProductImei $imei, string $type, string $label): void
    {
        $imei->update(['status' => ProductImei::STATUS_SOLD, 'sold_at' => now()]);
        $this->history($imei, $type, $doc, $label.' · '.$doc->code);
    }

    /** @return array<int, ProductImei> */
    private function pickImeis(Product $product, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            throw ValidationException::withMessages(['imei_ids' => "Chọn IMEI của {$product->name}."]);
        }

        return array_map(function (int $id) use ($product): ProductImei {
            $imei = ProductImei::query()->lockForUpdate()->where('product_id', $product->id)->find($id);
            if (! $imei || $imei->status !== ProductImei::STATUS_IN_STOCK) {
                throw ValidationException::withMessages(['imei_ids' => 'Có IMEI không còn trong kho, vui lòng chọn lại.']);
            }

            return $imei;
        }, $ids);
    }

    /** @return array<int, string> */
    private function codes(array $codes, Product $product, array &$seen): array
    {
        $codes = array_values(array_filter(array_map(fn ($c) => trim((string) $c), $codes), fn ($c) => $c !== ''));
        if ($codes === []) {
            throw ValidationException::withMessages(['items' => "Nhập hoặc quét IMEI của {$product->name}."]);
        }
        foreach ($codes as $code) {
            $key = mb_strtolower($code);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['items' => "IMEI {$code} bị nhập trùng."]);
            }
            $seen[$key] = true;
        }

        return $codes;
    }

    private function product(int $id): Product
    {
        $product = Product::query()->find($id);
        if (! $product) {
            throw ValidationException::withMessages(['product_id' => 'Chọn sản phẩm.']);
        }

        return $product;
    }

    private function variantId(Product $product, mixed $variantId): ?int
    {
        if ($variantId) {
            return ProductVariant::query()->where('product_id', $product->id)->findOrFail((int) $variantId)->id;
        }
        if ($product->variants()->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['items' => "Chọn biến thể cho {$product->name}."]);
        }

        return null;
    }

    private function isImei(Product $product): bool
    {
        return (bool) ($product->manage_stock_by_serial || $product->product_type === 'imei');
    }

    private function itemRow(Product $product, ?int $variantId, int $qty, float $unit, float $cost): array
    {
        return ['product_id' => $product->id, 'variant_id' => $variantId, 'quantity' => $qty, 'unit_amount' => $unit, 'line_amount' => $unit * $qty, 'unit_cost' => $cost];
    }

    private function record(array $attributes): TradeAdjustmentSettlement
    {
        return TradeAdjustmentSettlement::create($attributes);
    }

    private function lockLoan(int $id): TradeAdjustment
    {
        $doc = TradeAdjustment::query()->lockForUpdate()->findOrFail($id);
        if (! in_array($doc->kind, ['borrow', 'lend'], true)) {
            throw ValidationException::withMessages(['amount' => 'Không phải phiếu vay / mượn.']);
        }

        return $doc;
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
