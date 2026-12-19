<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductImeiHistory;
use App\Models\Repair;
use App\Models\Supplier;
use App\Models\TradeAdjustment;
use App\Models\TradeAdjustmentItem;
use App\Models\TradeAdjustmentSettlement;
use App\Services\Stock\ImeiStockSynchronizer;
use App\Support\TradeDeviceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bảo hành & đổi trả.
 *
 * Vòng đời một hồ sơ (stage): received (tiếp nhận) → processing (đang xử lý) → completed | rejected.
 * Tiền (nếu có) được theo dõi riêng bằng total_amount / settled_amount / status (open|settled).
 *
 * Nghiệp vụ gắn thiết bị: mở hồ sơ từ IMEI đã tra cứu → hệ thống lấy luôn khách, hóa đơn, giá bán và hạn bảo hành;
 * trạng thái IMEI + tồn kho được cập nhật đúng theo nghiệp vụ (không cộng/trừ tồn "mù" như trước).
 */
class TradeAdjustmentController extends Controller
{
    private const KINDS = ['customer_return', 'supplier_return', 'customer_warranty', 'supplier_warranty', 'borrow', 'lend'];
    private const TABS = [
        'customer' => ['customer_return', 'customer_warranty'],
        'supplier' => ['supplier_return', 'supplier_warranty'],
        'interstore' => ['borrow', 'lend'],
    ];
    /** Nghiệp vụ bắt buộc chọn đúng thiết bị khi sản phẩm quản lý theo IMEI. */
    private const DEVICE_KINDS = ['customer_return', 'customer_warranty', 'supplier_return', 'supplier_warranty'];
    private const WARRANTY_KINDS = ['customer_warranty', 'supplier_warranty'];

    public function index(Request $request): Response
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'customer';
        $stage = (string) $request->query('stage', 'open');
        $search = trim((string) $request->query('search', ''));

        $docs = TradeAdjustment::query()
            ->with([
                'items.product:id,name,sku,manage_stock_by_serial', 'items.imei:id,imei,serial,status,supplier_id',
                'settlements.product:id,name,sku', 'user:id,name',
                'sale:id,code', 'repair:id,code,status,imei', 'linkedAdjustment:id,code,kind,stage',
            ])
            ->whereIn('kind', self::TABS[$tab])
            ->when($stage === 'open', fn ($q) => $q->whereIn('stage', TradeDeviceContext::OPEN_STAGES))
            ->when(in_array($stage, ['received', 'processing', 'completed', 'rejected'], true), fn ($q) => $q->where('stage', $stage))
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(fn ($s) => $s->where('code', 'like', $like)->orWhere('party_name', 'like', $like)
                    ->orWhereHas('items', fn ($i) => $i->where('serial_number', 'like', $like)->orWhereHas('product', fn ($p) => $p->where('name', 'like', $like)))
                    ->orWhereHas('sale', fn ($sale) => $sale->where('code', 'like', $like)));
            })
            ->latest()->paginate(20)->withQueryString();

        $counts = TradeAdjustment::query()->selectRaw('kind, stage, count(*) as c')->groupBy('kind', 'stage')->get();
        $openCount = fn (string $tabKey) => (int) $counts->whereIn('kind', self::TABS[$tabKey])->whereIn('stage', TradeDeviceContext::OPEN_STAGES)->sum('c');

        // Mở sẵn hồ sơ từ thiết bị vừa tra cứu: /trade-adjustments?device=<IMEI>&kind=customer_warranty
        $prefill = null;
        if ($request->filled('device') && ($imei = TradeDeviceContext::findByCode((string) $request->query('device')))) {
            $prefill = ['device' => TradeDeviceContext::forImei($imei), 'kind' => in_array($request->query('kind'), self::KINDS, true) ? $request->query('kind') : null];
        }

        return Inertia::render('TradeAdjustments/Index', [
            'documents' => $docs,
            'filters' => ['tab' => $tab, 'stage' => $stage, 'search' => $search],
            'tabCounts' => ['customer' => $openCount('customer'), 'supplier' => $openCount('supplier'), 'interstore' => $openCount('interstore')],
            'prefill' => $prefill,
            'products' => Product::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku', 'stock', 'cost_price', 'sell_price', 'manage_stock_by_serial']),
            'customers' => Customer::query()->orderBy('full_name')->get(['id', 'full_name', 'phone']),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name', 'phone']),
        ]);
    }

    /** Tìm thiết bị để mở hồ sơ (IMEI/Serial, mã hóa đơn, khách đã mua, tên máy) kèm hạn bảo hành và nghiệp vụ được phép. */
    public function devices(Request $request): JsonResponse
    {
        return response()->json(TradeDeviceContext::search((string) $request->query('q', ''))->values());
    }

    public function availableImeis(Product $product): JsonResponse
    {
        return response()->json(
            ProductImei::query()->where('product_id', $product->id)->where('status', ProductImei::STATUS_IN_STOCK)
                ->orderBy('imei')->limit(200)->get(['id', 'imei', 'serial', 'sell_price'])
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', self::KINDS)],
            'party_type' => ['required', 'in:customer,supplier,store'],
            'party_id' => ['nullable', 'integer'], 'party_name' => ['required_if:party_type,store', 'nullable', 'string', 'max:190'],
            'due_date' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:2000'], 'reason' => ['nullable', 'string', 'max:2000'],
            'resolution' => ['nullable', 'in:refund,exchange'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.product_imei_id' => ['nullable', 'integer', 'exists:product_imeis,id'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'], 'items.*.unit_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.serial_number' => ['nullable', 'string', 'max:100'],
        ]);

        $kind = $data['kind'];
        $requiredParty = str_starts_with($kind, 'customer_') ? 'customer' : (str_starts_with($kind, 'supplier_') ? 'supplier' : 'store');
        if ($data['party_type'] !== $requiredParty) {
            throw ValidationException::withMessages(['party_type' => 'Loại đối tượng không khớp với nghiệp vụ đã chọn.']);
        }
        if ($kind === 'customer_return' && empty($data['resolution'])) {
            throw ValidationException::withMessages(['resolution' => 'Chọn hướng xử lý: hoàn tiền hoặc đổi sang sản phẩm khác.']);
        }

        $doc = DB::transaction(function () use ($data, $kind, $requiredParty): TradeAdjustment {
            $partyId = $data['party_id'] ?? null;
            $saleId = null;
            $warrantyState = null;
            $warrantyExpires = null;
            $rows = [];

            foreach ($data['items'] as $row) {
                $imei = null;
                if (! empty($row['product_imei_id'])) {
                    $imei = ProductImei::query()->lockForUpdate()->with(['product:id,name,manage_stock_by_serial', 'variant:id,product_id,sku,attributes'])->findOrFail($row['product_imei_id']);
                    if (! in_array($kind, self::DEVICE_KINDS, true)) {
                        throw ValidationException::withMessages(['items' => 'Vay mượn liên cửa hàng chưa hỗ trợ chọn theo IMEI.']);
                    }
                    $context = TradeDeviceContext::forImei($imei);
                    if (! ($context['allowed'][$kind]['ok'] ?? false)) {
                        throw ValidationException::withMessages(['items' => ($imei->imei ?: $imei->serial).': '.($context['allowed'][$kind]['reason'] ?? 'Không thể mở phiếu này.')]);
                    }
                    $row['product_id'] = $imei->product_id;
                    $row['serial_number'] = $imei->imei ?: $imei->serial;
                    $row['quantity'] = 1;
                    if (in_array($kind, ['customer_return', 'customer_warranty'], true)) {
                        // Khách, hóa đơn và giá luôn lấy từ lần bán gần nhất của chính thiết bị này.
                        $partyId = $context['sale']['customer_id'] ?? $partyId;
                        $saleId = $context['sale']['id'] ?? null;
                        $row['sale_item_id'] = $context['sale']['sale_item_id'] ?? null;
                        $paid = (float) ($context['sale']['paid_price'] ?? 0);
                        $row['unit_amount'] = $kind === 'customer_return' ? (float) ($row['unit_amount'] ?? $paid) : 0;
                        if ($row['unit_amount'] > $paid + 0.005) {
                            throw ValidationException::withMessages(['items' => 'Số tiền hoàn vượt giá khách đã mua ('.number_format($paid, 0, ',', '.').'đ).']);
                        }
                        $warrantyState = $context['customer_warranty']['state'];
                        $warrantyExpires = $context['customer_warranty']['expires_at'];
                    } elseif ($kind === 'supplier_warranty') {
                        $row['unit_amount'] = 0;
                        $warrantyState = $context['supplier_warranty']['state'];
                        $warrantyExpires = $context['supplier_warranty']['expires_at'];
                        $partyId = $partyId ?: ($context['supplier']['id'] ?? null);
                    } else {
                        $row['unit_amount'] = $row['unit_amount'] ?? $imei->cost_price ?? 0;
                        $partyId = $partyId ?: ($context['supplier']['id'] ?? null);
                    }
                }
                if (empty($row['product_id'])) {
                    throw ValidationException::withMessages(['items' => 'Mỗi dòng phải chọn thiết bị hoặc sản phẩm.']);
                }
                $row['imei'] = $imei;
                $row['quantity'] = (int) ($row['quantity'] ?? 1);
                $row['unit_amount'] = (float) ($row['unit_amount'] ?? 0);
                if ($kind === 'customer_warranty' || $kind === 'supplier_warranty') {
                    $row['unit_amount'] = 0;
                }
                $rows[] = $row;
            }

            if ($requiredParty !== 'store' && ! $partyId) {
                throw ValidationException::withMessages(['party_id' => $requiredParty === 'customer' ? 'Cần xác định khách hàng (chọn thiết bị đã bán hoặc chọn khách).' : 'Cần chọn nhà cung cấp.']);
            }
            $partyExists = $requiredParty === 'customer' ? Customer::query()->whereKey($partyId)->exists()
                : ($requiredParty === 'supplier' ? Supplier::query()->whereKey($partyId)->exists() : true);
            if (! $partyExists) {
                throw ValidationException::withMessages(['party_id' => 'Không tìm thấy khách hàng hoặc nhà cung cấp đã chọn.']);
            }

            $total = collect($rows)->sum(fn ($r) => $r['unit_amount'] * $r['quantity']);
            $doc = TradeAdjustment::create([
                'code' => 'GD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)), 'kind' => $kind,
                'party_type' => $data['party_type'], 'party_id' => $partyId, 'party_name' => $data['party_name'] ?? null,
                'sale_id' => $saleId, 'stage' => 'received', 'resolution' => $data['resolution'] ?? null,
                'warranty_state' => $warrantyState, 'warranty_expires_at' => $warrantyExpires,
                'total_amount' => $total, 'status' => $total > 0 ? 'open' : 'settled',
                'due_date' => $data['due_date'] ?? null, 'note' => $data['note'] ?? null, 'reason' => $data['reason'] ?? null,
                'user_id' => auth()->id(),
            ]);

            foreach ($rows as $row) {
                $this->applyLine($doc, $kind, $row);
            }

            // Phiếu không có tiền cần quyết toán và không có bước giao/nhận máy (đổi trả giá 0, vay mượn) coi như xong ngay.
            if ($total <= 0 && ! in_array($kind, self::WARRANTY_KINDS, true)) {
                $doc->update(['stage' => 'completed', 'closed_at' => now()]);
            }

            return $doc;
        });

        return back()->with('success', "Đã tạo hồ sơ {$doc->code}.");
    }

    /** Chuyển bước xử lý của một hồ sơ: chọn hướng xử lý, hoàn tất, từ chối. */
    public function transition(Request $request, TradeAdjustment $tradeAdjustment): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:repair,send_supplier,refund,reject,complete'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $redirect = null;

        DB::transaction(function () use ($tradeAdjustment, $data, &$redirect): void {
            $doc = TradeAdjustment::query()->lockForUpdate()->with('items.imei')->findOrFail($tradeAdjustment->id);
            if (! in_array($doc->stage, TradeDeviceContext::OPEN_STAGES, true)) {
                throw ValidationException::withMessages(['action' => 'Hồ sơ đã đóng, không thể xử lý tiếp.']);
            }
            $action = $data['action'];
            $isCustomerWarranty = $doc->kind === 'customer_warranty';
            $item = $doc->items->first();

            if (in_array($action, ['repair', 'send_supplier', 'refund'], true) && ! $isCustomerWarranty) {
                throw ValidationException::withMessages(['action' => 'Hướng xử lý này chỉ áp dụng cho phiếu bảo hành khách hàng.']);
            }

            switch ($action) {
                case 'repair':
                    if ($doc->repair_id) {
                        throw ValidationException::withMessages(['action' => 'Hồ sơ đã gắn phiếu sửa chữa.']);
                    }
                    $doc->update(['resolution' => 'repair', 'stage' => 'processing']);
                    // Mở form tiếp nhận sửa chữa với IMEI điền sẵn; form sẽ tự nhận diện bảo hành và gắn phiếu sửa về hồ sơ này.
                    $redirect = route('repairs.index', ['create' => 1, 'imei' => $item?->serial_number, 'trade' => $doc->id]);
                    break;

                case 'send_supplier':
                    $imei = $item?->imei ? ProductImei::query()->lockForUpdate()->find($item->product_imei_id) : null;
                    if (! $imei) {
                        throw ValidationException::withMessages(['action' => 'Chỉ gửi bảo hành NCC được khi hồ sơ gắn với một thiết bị có IMEI.']);
                    }
                    $supplierId = $data['supplier_id'] ?? $imei->supplier_id;
                    if (! $supplierId) {
                        throw ValidationException::withMessages(['supplier_id' => 'Máy chưa có nhà cung cấp, hãy chọn nhà cung cấp để gửi bảo hành.']);
                    }
                    $child = TradeAdjustment::create([
                        'code' => 'GD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)), 'kind' => 'supplier_warranty',
                        'party_type' => 'supplier', 'party_id' => $supplierId, 'linked_adjustment_id' => $doc->id,
                        'stage' => 'received', 'status' => 'settled', 'total_amount' => 0,
                        'reason' => $doc->reason, 'note' => 'Gửi NCC từ phiếu bảo hành khách '.$doc->code, 'user_id' => auth()->id(),
                    ]);
                    $this->applyLine($child, 'supplier_warranty', [
                        'product_id' => $item->product_id, 'imei' => $imei, 'product_imei_id' => $imei->id,
                        'serial_number' => $item->serial_number, 'quantity' => 1, 'unit_amount' => 0,
                    ]);
                    $doc->update(['resolution' => 'send_supplier', 'stage' => 'processing', 'resolution_note' => $data['note'] ?? null]);
                    break;

                case 'refund':
                    if (! $item?->product_imei_id || ! $doc->sale_id) {
                        throw ValidationException::withMessages(['action' => 'Hoàn tiền chỉ áp dụng cho thiết bị đã bán có hóa đơn.']);
                    }
                    $amount = (float) ($item->saleItem?->subtotal ?? 0);
                    $imei = ProductImei::query()->lockForUpdate()->findOrFail($item->product_imei_id);
                    $this->receiveBackIntoStock($doc, $imei, $item);
                    $item->update(['unit_amount' => $amount, 'line_amount' => $amount]);
                    $doc->update([
                        'resolution' => 'refund', 'stage' => 'processing', 'resolution_note' => $data['note'] ?? null,
                        'total_amount' => $amount, 'status' => $amount > 0 ? 'open' : 'settled',
                    ]);
                    if ($amount <= 0) {
                        $doc->update(['stage' => 'completed', 'closed_at' => now()]);
                    }
                    break;

                case 'reject':
                    if (blank($data['note'] ?? null)) {
                        throw ValidationException::withMessages(['note' => 'Nhập lý do từ chối.']);
                    }
                    $this->releaseDevice($doc);
                    $doc->update(['resolution' => 'reject', 'stage' => 'rejected', 'resolution_note' => $data['note'], 'status' => 'settled', 'closed_at' => now()]);
                    break;

                case 'complete':
                    $this->assertCanComplete($doc);
                    $this->completeDocument($doc, $data['note'] ?? null);
                    break;
            }
        });

        return $redirect ? redirect($redirect) : back()->with('success', 'Đã cập nhật hồ sơ.');
    }

    public function settle(Request $request, TradeAdjustment $tradeAdjustment): RedirectResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:cash,bank,product,debt'], 'amount' => ['required', 'numeric', 'gt:0'],
            'product_id' => ['required_if:method,product', 'nullable', 'exists:products,id'],
            'product_imei_id' => ['nullable', 'integer', 'exists:product_imeis,id'],
            'quantity' => ['required_if:method,product', 'nullable', 'integer', 'min:1'], 'note' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($tradeAdjustment, $data): void {
            $doc = TradeAdjustment::query()->lockForUpdate()->findOrFail($tradeAdjustment->id);
            $amount = round((float) $data['amount'], 2);
            $due = max(0, (float) $doc->total_amount - (float) $doc->settled_amount);
            if ($amount > $due + 0.005) throw ValidationException::withMessages(['amount' => 'Số quyết toán vượt quá số dư còn lại.']);
            if ($data['method'] === 'product') {
                $product = Product::query()->lockForUpdate()->findOrFail($data['product_id']);
                $qty = (int) $data['quantity'];
                // Nhận hàng vào kho khi khách/supplier hoàn trả hoặc cửa hàng đi mượn; xuất kho cho chiều ngược lại.
                $incoming = in_array($doc->kind, ['supplier_return', 'supplier_warranty', 'lend'], true);
                if ($product->manage_stock_by_serial) {
                    // Sản phẩm quản lý theo IMEI: phải chọn đúng máy xuất đi để tồn kho theo IMEI không lệch.
                    if ($incoming) {
                        throw ValidationException::withMessages(['product_id' => 'Sản phẩm quản lý theo IMEI: hãy nhập kho máy nhận về bằng phiếu nhập hàng.']);
                    }
                    if ($qty !== 1 || empty($data['product_imei_id'])) {
                        throw ValidationException::withMessages(['product_imei_id' => 'Chọn đúng một IMEI còn trong kho để giao cho khách.']);
                    }
                    $imei = ProductImei::query()->lockForUpdate()->where('product_id', $product->id)->findOrFail($data['product_imei_id']);
                    if ($imei->status !== ProductImei::STATUS_IN_STOCK) {
                        throw ValidationException::withMessages(['product_imei_id' => 'IMEI này không còn trong kho.']);
                    }
                    $imei->update(['status' => ProductImei::STATUS_SOLD, 'sold_at' => now()]);
                    $this->history($imei, 'trade_exchange', $doc, 'Giao đổi theo hồ sơ '.$doc->code);
                    app(ImeiStockSynchronizer::class)->sync($product);
                } else {
                    if (! $incoming && (int) $product->stock < $qty) throw ValidationException::withMessages(['quantity' => 'Tồn kho không đủ để giao sản phẩm quyết toán.']);
                    $incoming ? $product->increment('stock', $qty) : $product->decrement('stock', $qty);
                }
            }
            TradeAdjustmentSettlement::create(['trade_adjustment_id' => $doc->id, 'method' => $data['method'], 'amount' => $amount, 'product_id' => $data['product_id'] ?? null, 'quantity' => $data['quantity'] ?? null, 'note' => $data['note'] ?? null, 'user_id' => auth()->id()]);
            $doc->settled_amount = min((float) $doc->total_amount, (float) $doc->settled_amount + $amount);
            $doc->status = $doc->settled_amount + 0.005 >= $doc->total_amount ? 'settled' : 'open';
            $doc->save();

            // Phiếu thuần tiền/hàng (đổi trả, trả NCC, vay mượn) xong quyết toán là xong hồ sơ.
            // Phiếu bảo hành còn bước giao/nhận máy nên vẫn do người dùng bấm "Hoàn tất".
            $closesBySettlement = ! in_array($doc->kind, self::WARRANTY_KINDS, true) || $doc->resolution === 'refund';
            if ($doc->status === 'settled' && $closesBySettlement && in_array($doc->stage, TradeDeviceContext::OPEN_STAGES, true)) {
                $this->completeDocument($doc, null);
            }
        });

        return back()->with('success', 'Đã ghi nhận quyết toán.');
    }

    /* ------------------------------------------------------------------
     | Xử lý từng dòng hàng theo nghiệp vụ
     |------------------------------------------------------------------*/

    private function applyLine(TradeAdjustment $doc, string $kind, array $row): void
    {
        /** @var ProductImei|null $imei */
        $imei = $row['imei'] ?? null;
        $qty = (int) $row['quantity'];
        $unit = (float) $row['unit_amount'];

        $item = $doc->items()->create([
            'product_id' => $row['product_id'], 'product_imei_id' => $imei?->id, 'sale_item_id' => $row['sale_item_id'] ?? null,
            'quantity' => $qty, 'unit_amount' => $unit, 'line_amount' => $qty * $unit,
            'serial_number' => $row['serial_number'] ?? null, 'imei_status_before' => $imei?->status,
        ]);

        if ($imei) {
            // Thiết bị theo IMEI: đổi trạng thái IMEI rồi đồng bộ tồn kho (cách duy nhất không làm lệch tồn).
            match ($kind) {
                'customer_return' => $this->receiveBackIntoStock($doc, $imei, $item),
                'customer_warranty' => $this->history($imei, 'warranty_received', $doc, 'Tiếp nhận bảo hành khách '.$doc->code),
                'supplier_warranty' => $this->moveImei($doc, $imei, TradeDeviceContext::STATUS_AT_SUPPLIER, 'supplier_warranty_sent', 'Gửi bảo hành nhà cung cấp'),
                'supplier_return' => $this->moveImei($doc, $imei, TradeDeviceContext::STATUS_SUPPLIER_RETURNED, 'supplier_returned', 'Trả hàng nhà cung cấp'),
                default => null,
            };

            return;
        }

        // Hàng không theo IMEI: giữ cách tính tồn theo số lượng như trước.
        $product = Product::query()->lockForUpdate()->findOrFail($row['product_id']);
        if ($product->manage_stock_by_serial && in_array($kind, self::DEVICE_KINDS, true)) {
            throw ValidationException::withMessages(['items' => "{$product->name} quản lý theo IMEI: hãy chọn đúng thiết bị (tìm theo IMEI/Serial) thay vì chọn sản phẩm."]);
        }
        if (in_array($kind, ['supplier_return', 'lend'], true) && (int) $product->stock < $qty) {
            throw ValidationException::withMessages(['items' => "Tồn kho {$product->name} không đủ để xuất {$qty} sản phẩm."]);
        }
        if (in_array($kind, ['customer_return', 'borrow'], true)) $product->increment('stock', $qty);
        if (in_array($kind, ['supplier_return', 'lend'], true)) $product->decrement('stock', $qty);
    }

    /** Khách trả máy: IMEI về kho (giống hủy hóa đơn), đồng bộ tồn, ghi lịch sử. */
    private function receiveBackIntoStock(TradeAdjustment $doc, ProductImei $imei, TradeAdjustmentItem $item): void
    {
        if ($imei->status === ProductImei::STATUS_IN_STOCK) {
            return;
        }
        $imei->update(['status' => ProductImei::STATUS_IN_STOCK, 'sold_at' => null]);
        $this->history($imei, 'customer_return', $doc, 'Khách trả máy theo hồ sơ '.$doc->code);
        app(ImeiStockSynchronizer::class)->sync($imei->product_id);
    }

    private function moveImei(TradeAdjustment $doc, ProductImei $imei, string $status, string $historyType, string $note): void
    {
        $imei->update(['status' => $status]);
        $this->history($imei, $historyType, $doc, $note.' · '.$doc->code);
        app(ImeiStockSynchronizer::class)->sync($imei->product_id);
    }

    /** Hồ sơ đóng mà máy đang ở trạng thái do hồ sơ đặt (vd. đang ở NCC) thì trả về trạng thái trước đó. */
    private function releaseDevice(TradeAdjustment $doc): void
    {
        foreach ($doc->items as $item) {
            $imei = $item->product_imei_id ? ProductImei::query()->lockForUpdate()->find($item->product_imei_id) : null;
            if ($imei && $imei->status === TradeDeviceContext::STATUS_AT_SUPPLIER && $item->imei_status_before) {
                $imei->update(['status' => $item->imei_status_before]);
                $this->history($imei, 'supplier_warranty_received', $doc, 'Nhận lại từ nhà cung cấp · '.$doc->code);
                app(ImeiStockSynchronizer::class)->sync($imei->product_id);
            }
        }
    }

    private function assertCanComplete(TradeAdjustment $doc): void
    {
        if ($doc->kind === 'customer_warranty') {
            if ($doc->resolution === 'repair') {
                $repair = $doc->repair_id ? Repair::query()->find($doc->repair_id) : null;
                if (! $repair) {
                    throw ValidationException::withMessages(['action' => 'Chưa có phiếu sửa chữa gắn với hồ sơ này. Hãy tạo phiếu sửa từ nút "Sửa bảo hành".']);
                }
                if (! in_array($repair->status, ['completed', 'returned', 'cancelled'], true)) {
                    throw ValidationException::withMessages(['action' => "Phiếu sửa {$repair->code} chưa hoàn tất."]);
                }
            }
            if ($doc->resolution === 'send_supplier') {
                $child = TradeAdjustment::query()->where('linked_adjustment_id', $doc->id)->latest('id')->first();
                if ($child && in_array($child->stage, TradeDeviceContext::OPEN_STAGES, true)) {
                    throw ValidationException::withMessages(['action' => "Máy còn ở nhà cung cấp (phiếu {$child->code}). Hãy nhận máy về trước."]);
                }
            }
        }
        if ($doc->status !== 'settled') {
            throw ValidationException::withMessages(['action' => 'Còn số dư chưa quyết toán.']);
        }
    }

    private function completeDocument(TradeAdjustment $doc, ?string $note): void
    {
        // Phiếu gửi NCC: nhận máy về = trả IMEI về trạng thái trước khi gửi.
        if ($doc->kind === 'supplier_warranty') {
            $doc->loadMissing('items');
            $this->releaseDevice($doc);
        }
        $doc->update(['stage' => 'completed', 'closed_at' => now(), 'resolution_note' => $note ?: $doc->resolution_note]);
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
