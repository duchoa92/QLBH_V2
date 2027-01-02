<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductImeiHistory;
use App\Models\ProductStockBatch;
use App\Models\Repair;
use App\Models\Supplier;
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
                'items.product:id,name,sku,manage_stock_by_serial,product_type', 'items.imei:id,imei,serial,status,supplier_id',
                'settlements.product:id,name,sku', 'settlements.imei:id,imei,serial', 'settlements.variant:id,attributes,sku', 'items.variant:id,attributes,sku', 'user:id,name',
                'sale:id,code', 'repair:id,code,status,imei', 'linkedAdjustment:id,code,kind,stage',
                'replacements.product:id,name,sku', 'gifts.product:id,name',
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

        // NCC mặc định cho từng dòng: NCC ghi trên máy, không có thì NCC của lần nhập gần nhất của sản phẩm.
        $supplierByProduct = TradeDeviceContext::supplierMapForProducts($docs->getCollection()->flatMap(fn ($d) => $d->items)->pluck('product_id'));
        $docs->getCollection()->each(fn ($d) => $d->items->each(fn ($item) => $item->setAttribute('default_supplier_id', $item->imei?->supplier_id ?: ($supplierByProduct[$item->product_id]['id'] ?? null))));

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
        return response()->json(TradeDeviceContext::search((string) $request->query('q', ''), 12, (string) $request->query('scope') === 'supplier')->values());
    }

    /** Tìm hàng giao đổi / chọn sản phẩm bằng cách gõ hoặc quét mã (IMEI, Serial, mã vạch, SKU, tên). */
    public function lookup(Request $request): JsonResponse
    {
        return response()->json(TradeDeviceContext::lookup(
            (string) $request->query('q', ''),
            (string) $request->query('scope', 'stock') === 'product' ? 'product' : 'stock',
            $request->boolean('with_imei_products'),
        )->values());
    }

    public function availableImeis(Product $product): JsonResponse
    {
        return response()->json(
            ProductImei::query()->where('product_id', $product->id)->where('status', ProductImei::STATUS_IN_STOCK)
                ->orderBy('imei')->limit(200)->get(['id', 'imei', 'serial', 'sell_price', 'cost_price', 'variant_id'])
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
            'items.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            // Thiết bị chưa có trong dữ liệu (chưa nhập kho / chưa bán) nhưng cần gửi bảo hành hoặc trả NCC.
            'items.*.new_device' => ['nullable', 'array'],
            'items.*.new_device.product_id' => ['required_with:items.*.new_device', 'integer', 'exists:products,id'],
            'items.*.new_device.imei' => ['nullable', 'string', 'max:100'],
            'items.*.new_device.serial' => ['nullable', 'string', 'max:100'],
            'items.*.new_device.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.new_device.cost_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.new_device.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
        ]);

        $kind = $data['kind'];
        if (in_array($kind, ['borrow', 'lend'], true)) {
            throw ValidationException::withMessages(['kind' => 'Vay / mượn hàng được lập ở tab Vay mượn.']);
        }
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
                if (! empty($row['new_device'])) {
                    $row['product_imei_id'] = $this->registerNewDevice($row['new_device'], $kind, $data['party_id'] ?? null)->id;
                }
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
            'action' => ['required', 'in:repair,send_supplier,refund,reject,complete,exchange_now,supplier_exchange,supplier_refund'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'replacement_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            // Đổi sang hàng giá khác: giá bán của hàng đổi (so với giá khách đã mua để tính chênh lệch).
            'replacement_unit_price' => ['nullable', 'numeric', 'min:0'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'note' => ['nullable', 'string', 'max:1000'],
            // Đổi ngay cho khách: máy / sản phẩm lấy từ kho giao khách (+ tùy chọn gửi hàng lỗi cho NCC).
            'replacement_imei_id' => ['nullable', 'integer', 'exists:product_imeis,id'],
            'replacement_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'replacement_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'to_supplier' => ['nullable', 'boolean'],
            // NCC đổi máy mới: IMEI / Serial máy nhận về.
            'new_imei' => ['nullable', 'string', 'max:100'],
            'new_serial' => ['nullable', 'string', 'max:100'],
            'new_cost_price' => ['nullable', 'numeric', 'min:0'],
            'new_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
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

            if (in_array($action, ['supplier_exchange', 'supplier_refund'], true) && $doc->kind !== 'supplier_warranty') {
                throw ValidationException::withMessages(['action' => 'Nhận đổi từ NCC chỉ áp dụng cho phiếu gửi bảo hành nhà cung cấp.']);
            }
            if (in_array($action, ['repair', 'send_supplier', 'refund', 'exchange_now'], true) && ! $isCustomerWarranty) {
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

                case 'exchange_now':
                    $this->exchangeNow($doc, $item, $data);
                    break;

                case 'supplier_exchange':
                    $this->receiveSupplierExchange($doc, $item, $data);
                    break;

                case 'supplier_refund':
                    // NCC không đổi / không sửa mà hoàn tiền (hoặc ghi giảm công nợ): máy ở lại NCC, tiền về cửa hàng.
                    $amount = round((float) ($data['amount'] ?? 0), 2);
                    $imei = $item?->product_imei_id ? ProductImei::query()->lockForUpdate()->find($item->product_imei_id) : null;
                    if ($imei) {
                        $this->moveImei($doc, $imei, TradeDeviceContext::STATUS_SUPPLIER_RETURNED, 'supplier_refunded', 'NCC hoàn tiền / ghi giảm công nợ');
                    }
                    $doc->update([
                        'resolution' => 'supplier_refund', 'direction' => 'receive_party', 'total_amount' => $amount, 'resolution_note' => $data['note'] ?? null,
                        'status' => $amount > 0 ? 'open' : 'settled', 'stage' => $amount > 0 ? 'processing' : 'completed', 'closed_at' => $amount > 0 ? null : now(),
                    ]);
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
            'variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'quantity' => ['required_if:method,product', 'nullable', 'integer', 'min:1'], 'note' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($tradeAdjustment, $data): void {
            $doc = TradeAdjustment::query()->lockForUpdate()->findOrFail($tradeAdjustment->id);
            if (in_array($doc->kind, ['borrow', 'lend'], true)) {
                throw ValidationException::withMessages(['amount' => 'Phiếu vay / mượn trả ở tab Vay mượn.']);
            }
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
                    $variantId = ! empty($data['variant_id']) ? (int) $data['variant_id'] : null;
                    $incoming ? $this->addStock($product, $qty, null, $variantId) : $this->takeStock($product, $qty, $variantId);
                }
            }
            // Khách: "gạch nợ" khi cửa hàng phải hoàn tiền, "ghi nợ" khi khách phải bù thêm — số dư công nợ đổi thật.
            if ($data['method'] === 'debt' && $doc->party_type === 'customer' && $doc->party_id) {
                $customer = Customer::query()->lockForUpdate()->find($doc->party_id);
                if ($customer) {
                    $before = (float) $customer->debt_balance;
                    $isOffset = $doc->direction !== 'receive_party';
                    if ($isOffset && $amount > $before + 0.005) {
                        throw ValidationException::withMessages(['amount' => 'Số gạch nợ vượt công nợ hiện tại của khách ('.number_format($before, 0, ',', '.').'đ).']);
                    }
                    $after = $isOffset ? max(0.0, $before - $amount) : $before + $amount;
                    \App\Models\CustomerDebt::query()->create([
                        'customer_id' => $customer->id, 'type' => $isOffset ? 'decrease' : 'increase', 'amount' => $amount,
                        'source_type' => TradeAdjustment::class, 'source_id' => $doc->id,
                        'note' => ($isOffset ? 'Gạch nợ' : 'Ghi nợ chênh lệch').' từ phiếu '.$doc->code, 'debt_before' => round($before, 2), 'debt_after' => round($after, 2), 'user_id' => auth()->id(),
                    ]);
                    $customer->forceFill(['debt_balance' => $after])->save();
                }
            }
            TradeAdjustmentSettlement::create(['trade_adjustment_id' => $doc->id, 'method' => $data['method'], 'amount' => $amount, 'product_id' => $data['product_id'] ?? null, 'variant_id' => $data['variant_id'] ?? null, 'quantity' => $data['quantity'] ?? null, 'note' => $data['note'] ?? null, 'user_id' => auth()->id()]);
            $doc->settled_amount = min((float) $doc->total_amount, (float) $doc->settled_amount + $amount);
            $doc->status = $doc->settled_amount + 0.005 >= $doc->total_amount ? 'settled' : 'open';
            $doc->save();

            // Phiếu thuần tiền/hàng (đổi trả, trả NCC, vay mượn) xong quyết toán là xong hồ sơ.
            // Phiếu bảo hành còn bước giao/nhận máy nên vẫn do người dùng bấm "Hoàn tất".
            $closesBySettlement = ! in_array($doc->kind, self::WARRANTY_KINDS, true) || in_array($doc->resolution, ['refund', 'exchange_now', 'supplier_refund'], true);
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
            'product_id' => $row['product_id'], 'variant_id' => $imei ? $imei->variant_id : ($row['variant_id'] ?? null), 'product_imei_id' => $imei?->id, 'sale_item_id' => $row['sale_item_id'] ?? null,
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
        // Tồn kho phải đổi đúng biến thể (không chỉ tồn tổng của sản phẩm).
        $variant = $this->variantOf($product, $row['variant_id'] ?? null);
        $holderStock = (int) ($variant?->stock ?? $product->stock);
        if ($kind === 'supplier_return' && $holderStock < $qty) {
            throw ValidationException::withMessages(['items' => "Tồn kho {$product->name} không đủ để xuất {$qty} sản phẩm."]);
        }
        // Hàng không IMEI còn trong kho (chưa bán) gửi NCC bảo hành: rời kho cho tới khi nhận lại / NCC đổi. Hàng của khách đã bán thì tồn không đổi.
        if ($kind === 'supplier_warranty' && ! $doc->linked_adjustment_id) {
            $this->takeStock($product, $qty, $variant?->id);
        }
        if ($kind === 'customer_return') $this->addStock($product, $qty, null, $variant?->id);
        if ($kind === 'supplier_return') $this->takeStock($product, $qty, $variant?->id);
    }

    /**
     * Đổi ngay cho khách: giao máy / sản phẩm khác lấy từ kho, hồ sơ hoàn tất.
     * Máy lỗi nhận lại chuyển sang "defective" (không tính tồn bán được) hoặc đi thẳng sang NCC nếu chọn gửi.
     * Kho khớp thực tế: -1 máy đổi giao khách; máy lỗi không nhập kho; khi NCC đổi lại (supplier_exchange) mới +1.
     */
    private function exchangeNow(TradeAdjustment $doc, ?TradeAdjustmentItem $item, array $data): void
    {
        if (! $item) {
            throw ValidationException::withMessages(['action' => 'Hồ sơ chưa có thiết bị / sản phẩm để đổi.']);
        }
        $oldImei = $item->product_imei_id ? ProductImei::query()->lockForUpdate()->find($item->product_imei_id) : null;
        $qty = max(1, (int) $item->quantity);
        $update = [];
        $replacementCost = 0.0;
        $replacementVariant = null;

        // Hạn bảo hành còn lại của máy cũ được giữ cho máy đổi (tính trước khi đổi trạng thái máy cũ).
        $carryExpiry = null;
        if ($oldImei) {
            $expires = TradeDeviceContext::forImei($oldImei)['customer_warranty']['expires_at'] ?? null;
            $carryExpiry = $expires && \Illuminate\Support\Carbon::parse($expires)->isFuture() ? \Illuminate\Support\Carbon::parse($expires) : null;
        }

        if (! empty($data['replacement_imei_id'])) {
            $replacement = ProductImei::query()->lockForUpdate()->findOrFail($data['replacement_imei_id']);
            if ($replacement->status !== ProductImei::STATUS_IN_STOCK) {
                throw ValidationException::withMessages(['replacement_imei_id' => 'Máy thay thế không còn trong kho.']);
            }
            if ($oldImei && $replacement->id === $oldImei->id) {
                throw ValidationException::withMessages(['replacement_imei_id' => 'Máy đổi phải khác máy đang bảo hành.']);
            }
            $replacement->forceFill([
                'status' => ProductImei::STATUS_SOLD, 'sold_at' => now(),
                'customer_warranty_expires_at' => $carryExpiry,
            ])->save();
            $this->history($replacement, 'warranty_exchange_out', $doc, 'Giao đổi cho khách theo hồ sơ '.$doc->code);
            app(ImeiStockSynchronizer::class)->sync($replacement->product_id);
            $replacementCost = (float) $replacement->cost_price;
            $replacementVariant = $replacement->variant_id ? (int) $replacement->variant_id : null;
            $update = [
                'replacement_product_id' => $replacement->product_id, 'replacement_imei_id' => $replacement->id,
                'replacement_quantity' => 1, 'replacement_serial' => $replacement->imei ?: $replacement->serial,
            ];
        } elseif (! empty($data['replacement_product_id'])) {
            $product = Product::query()->lockForUpdate()->findOrFail($data['replacement_product_id']);
            if ($product->manage_stock_by_serial || $product->product_type === 'imei') {
                throw ValidationException::withMessages(['replacement_product_id' => "{$product->name} quản lý theo IMEI: hãy chọn đúng máy (quét IMEI / Serial) để giao khách."]);
            }
            $giveQty = (int) ($data['replacement_quantity'] ?? $qty);
            $replacementCost = $this->takeStock($product, $giveQty, ! empty($data['replacement_variant_id']) ? (int) $data['replacement_variant_id'] : null);
            $replacementVariant = ! empty($data['replacement_variant_id']) ? (int) $data['replacement_variant_id'] : null;
            $update = [
                'replacement_product_id' => $product->id, 'replacement_imei_id' => null,
                'replacement_quantity' => $giveQty, 'replacement_serial' => null,
            ];
        } else {
            throw ValidationException::withMessages(['replacement_imei_id' => 'Chọn (hoặc quét) máy / sản phẩm giao đổi cho khách.']);
        }

        // Máy lỗi khách trả: còn ở khách (sold) → nhận về, đánh dấu lỗi. Đã ở NCC / đã trả NCC (luồng chờ NCC) thì giữ nguyên.
        if ($oldImei && $oldImei->status === ProductImei::STATUS_SOLD) {
            $oldImei->update(['status' => TradeDeviceContext::STATUS_DEFECTIVE]);
            $this->history($oldImei, 'warranty_defective_received', $doc, 'Nhận máy lỗi từ khách, đã giao máy đổi · '.$doc->code);
            app(ImeiStockSynchronizer::class)->sync($oldImei->product_id);
        }

        $item->update($update);

        // Gửi luôn hàng lỗi cho NCC để chờ đổi lại.
        if (! empty($data['to_supplier'])) {
            $supplierId = $data['supplier_id'] ?? $oldImei?->supplier_id;
            if (! $supplierId) {
                throw ValidationException::withMessages(['supplier_id' => 'Chọn nhà cung cấp để gửi hàng lỗi.']);
            }
            $alreadyAtSupplier = $oldImei && in_array($oldImei->status, [TradeDeviceContext::STATUS_AT_SUPPLIER, TradeDeviceContext::STATUS_SUPPLIER_RETURNED], true);
            if (! $alreadyAtSupplier) {
                $child = TradeAdjustment::create([
                    'code' => 'GD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)), 'kind' => 'supplier_warranty',
                    'party_type' => 'supplier', 'party_id' => $supplierId, 'linked_adjustment_id' => $doc->id,
                    'stage' => 'received', 'status' => 'settled', 'total_amount' => 0,
                    'reason' => $doc->reason, 'note' => 'Hàng lỗi khách đã đổi · gửi NCC từ phiếu '.$doc->code, 'user_id' => auth()->id(),
                ]);
                $this->applyLine($child, 'supplier_warranty', [
                    'product_id' => $item->product_id, 'imei' => $oldImei?->fresh(), 'product_imei_id' => $oldImei?->id,
                    'serial_number' => $item->serial_number, 'quantity' => $qty, 'unit_amount' => 0,
                ]);
            }
        }

        // Đổi sang hàng giá khác: tính chênh lệch so với giá khách đã mua (khách bù thêm hoặc cửa hàng hoàn lại).
        $diff = 0.0;
        $revenueDelta = 0.0;
        $costDelta = 0.0;
        if (isset($data['replacement_unit_price']) && $data['replacement_unit_price'] !== null) {
            $paidUnit = $item->saleItem ? round((float) $item->saleItem->subtotal / max(1, (int) $item->saleItem->quantity), 2) : 0.0;
            $giveQty = (int) ($update['replacement_quantity'] ?? 1);
            $diff = round(((float) $data['replacement_unit_price'] - $paidUnit) * $giveQty, 2);
            $oldCost = (float) ($item->saleItem?->unit_cost ?? $oldImei?->cost_price ?? 0) * $qty;
            $sameGoods = (int) ($update['replacement_product_id'] ?? 0) === (int) $item->product_id && (int) ($replacementVariant ?? 0) === (int) ($item->variant_id ?? 0);
            $revenueDelta = $diff;
            $costDelta = $sameGoods ? 0.0 : round($replacementCost - $oldCost, 2);
        }
        $open = abs($diff) > 0.005;
        $doc->update([
            'resolution' => 'exchange_now', 'stage' => $open ? 'processing' : 'completed', 'closed_at' => $open ? null : now(), 'status' => $open ? 'open' : 'settled',
            'direction' => $diff >= 0 ? 'receive_party' : 'pay_party', 'total_amount' => abs($diff), 'exchange_amount' => max(0, $diff),
            'revenue_delta' => $revenueDelta, 'cost_delta' => $costDelta, 'report_date' => $open || $revenueDelta != 0 || $costDelta != 0 ? now()->toDateString() : null,
            'resolution_note' => $data['note'] ?? $doc->resolution_note,
        ]);
    }

    /**
     * NCC đổi cho máy / sản phẩm mới: máy cũ ở lại NCC, máy mới (IMEI/Serial mới) nhập vào kho → tồn khớp.
     * Hàng không theo IMEI: cộng đúng số lượng NCC đổi vào kho.
     */
    private function receiveSupplierExchange(TradeAdjustment $doc, ?TradeAdjustmentItem $item, array $data): void
    {
        if (! $item) {
            throw ValidationException::withMessages(['action' => 'Phiếu chưa có thiết bị / sản phẩm.']);
        }
        $old = $item->product_imei_id ? ProductImei::query()->lockForUpdate()->find($item->product_imei_id) : null;
        $update = [];

        if ($old) {
            $code = TradeDeviceContext::clean((string) ($data['new_imei'] ?? ''));
            $serial = TradeDeviceContext::clean((string) ($data['new_serial'] ?? ''));
            if ($code === '' && $serial === '') {
                throw ValidationException::withMessages(['new_imei' => 'Nhập hoặc quét IMEI / Serial của máy NCC đổi cho.']);
            }
            foreach (array_filter([$code, $serial]) as $c) {
                if (ProductImei::withTrashed()->where(fn ($q) => $q->where('imei', $c)->orWhere('serial', $c))->exists()) {
                    throw ValidationException::withMessages(['new_imei' => "{$c} đã tồn tại trong hệ thống."]);
                }
            }
            $new = $old->replicate([
                'imei', 'serial', 'status', 'sold_at', 'sale_id', 'customer_id', 'customer_warranty_expires_at', 'customer_warranty_days',
                'customer_warranty_voided_at', 'customer_warranty_void_reason', 'warranty_expired_at', 'imported_at', 'created_at', 'updated_at', 'deleted_at',
            ]);
            if (! empty($data['new_variant_id'])) {
                $new->variant_id = $this->variantOf(Product::query()->findOrFail($old->product_id), $data['new_variant_id'])->id;
            }
            $new->forceFill([
                'imei' => $code !== '' ? $code : null, 'serial' => $serial !== '' ? $serial : null,
                'status' => ProductImei::STATUS_IN_STOCK, 'imported_at' => now(),
                'cost_price' => isset($data['new_cost_price']) && $data['new_cost_price'] !== null ? (float) $data['new_cost_price'] : $old->cost_price,
                'note' => trim('NCC đổi thay máy '.($old->imei ?: $old->serial).' · '.$doc->code),
            ])->save();

            $old->update(['status' => TradeDeviceContext::STATUS_SUPPLIER_RETURNED]);
            $this->history($old, 'supplier_exchanged', $doc, 'NCC đã đổi máy mới '.($code ?: $serial).' · '.$doc->code);
            $this->history($new, 'supplier_exchange_in', $doc, 'Nhận máy đổi từ NCC thay '.($old->imei ?: $old->serial).' · '.$doc->code);
            app(ImeiStockSynchronizer::class)->sync($new->product_id);
            $update = ['replacement_product_id' => $new->product_id, 'replacement_imei_id' => $new->id, 'replacement_quantity' => 1, 'replacement_serial' => $code ?: $serial];
            $label = $code ?: $serial;
        } else {
            $product = Product::query()->lockForUpdate()->findOrFail($item->product_id);
            $receiveQty = (int) ($data['replacement_quantity'] ?? $item->quantity);
            $variantId = $data['new_variant_id'] ?? $item->variant_id;
            $this->addStock($product, $receiveQty, isset($data['new_cost_price']) ? (float) $data['new_cost_price'] : null, $variantId ? (int) $variantId : null);
            $update = ['replacement_product_id' => $product->id, 'replacement_imei_id' => null, 'replacement_quantity' => $receiveQty, 'replacement_serial' => null];
            $label = "{$product->name} × {$receiveQty}";
        }

        $item->update($update);
        $doc->update([
            'resolution' => 'supplier_exchange', 'stage' => 'completed', 'closed_at' => now(), 'status' => 'settled',
            'resolution_note' => $data['note'] ?? $doc->resolution_note,
        ]);

        // Khách đang chờ: ghi chú ở hồ sơ bảo hành khách để giao máy đổi bằng "Đổi ngay".
        if ($doc->linked_adjustment_id && ($parent = TradeAdjustment::query()->lockForUpdate()->find($doc->linked_adjustment_id)) && in_array($parent->stage, TradeDeviceContext::OPEN_STAGES, true)) {
            $parent->update(['resolution_note' => trim(($parent->resolution_note ? $parent->resolution_note."\n" : '').'NCC đã đổi: '.$label.' — bấm "Giao máy đổi cho khách" để giao.')]);
        }
    }

    /** Trừ tồn hàng không theo IMEI (theo biến thể nếu có) và lô FIFO, trả về tổng giá vốn xuất. */
    private function takeStock(Product $product, int $qty, ?int $variantId = null): float
    {
        if (! $variantId) {
            $this->assertSimpleStock($product);
        }
        $allocator = app(StockBatchAllocator::class);
        $allocator->ensureCoverage($product->id, $variantId);
        $product->refresh();
        $holder = $variantId ? \App\Models\ProductVariant::query()->lockForUpdate()->where('product_id', $product->id)->findOrFail($variantId) : $product;
        $negative = filter_var(setting('allow_negative_stock', false), FILTER_VALIDATE_BOOLEAN);
        if (! $negative && (int) $holder->stock < $qty) {
            throw ValidationException::withMessages(['replacement_product_id' => "Tồn kho {$product->name} không đủ để giao {$qty}."]);
        }
        $remaining = $qty;
        $cost = 0.0;
        foreach (ProductStockBatch::query()->where('product_id', $product->id)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->where('remaining_quantity', '>', 0)->orderBy('imported_at')->orderBy('id')->lockForUpdate()->get() as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (int) $batch->remaining_quantity);
            $batch->decrement('remaining_quantity', $take);
            $cost += $take * (float) $batch->cost_price;
            $remaining -= $take;
        }
        $cost += $remaining * (float) ($holder->cost_price ?? 0);
        $holder->decrement('stock', $qty);
        if ($variantId) {
            $product->decrement('stock', $qty);
        }

        return round($cost, 2);
    }

    /** Cộng tồn hàng không theo IMEI (đúng biến thể) kèm một lô mới để bán được ngay. */
    private function addStock(Product $product, int $qty, ?float $cost = null, ?int $variantId = null): void
    {
        $variant = $this->variantOf($product, $variantId);
        app(StockBatchAllocator::class)->ensureCoverage($product->id, $variant?->id);
        ProductStockBatch::create([
            'product_id' => $product->id, 'variant_id' => $variant?->id, 'initial_quantity' => $qty, 'remaining_quantity' => $qty,
            'cost_price' => round($cost ?? (float) ($variant?->cost_price ?? $product->cost_price), 2), 'sell_price' => (float) ($variant?->sell_price ?? $product->sell_price),
            'imported_at' => now()->toDateString(), 'is_opening_balance' => false,
        ]);
        $variant?->increment('stock', $qty);
        $product->increment('stock', $qty);
    }

    /** Biến thể bắt buộc khi sản phẩm có biến thể đang bán. */
    private function variantOf(Product $product, mixed $variantId): ?\App\Models\ProductVariant
    {
        if ($variantId) {
            return \App\Models\ProductVariant::query()->lockForUpdate()->where('product_id', $product->id)->findOrFail((int) $variantId);
        }
        $this->assertSimpleStock($product);

        return null;
    }

    private function assertSimpleStock(Product $product): void
    {
        if ($product->variants()->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['items' => "{$product->name} có biến thể: hãy chọn đúng biến thể."]);
        }
    }

    /**
     * Thêm vào dữ liệu một máy chưa có (hàng lỗi ngay từ khi nhập, chưa bán) để gửi bảo hành / trả NCC.
     * Máy tạo ở trạng thái trong kho rồi đi theo luồng bình thường (sang "Đang ở NCC"), nên tồn kho không bị lệch;
     * nhận lại bản sửa xong thì máy về kho, NCC đổi máy mới thì máy mới vào kho.
     */
    private function registerNewDevice(array $device, string $kind, mixed $partyId): ProductImei
    {
        if (! in_array($kind, ['supplier_warranty', 'supplier_return'], true)) {
            throw ValidationException::withMessages(['items' => 'Chỉ thêm máy mới khi gửi bảo hành hoặc trả nhà cung cấp.']);
        }
        $code = TradeDeviceContext::clean((string) ($device['imei'] ?? ''));
        $serial = TradeDeviceContext::clean((string) ($device['serial'] ?? ''));
        if ($code === '' && $serial === '') {
            throw ValidationException::withMessages(['items' => 'Nhập hoặc quét IMEI / Serial của thiết bị cần gửi.']);
        }
        foreach (array_filter([$code, $serial]) as $c) {
            if (ProductImei::withTrashed()->where(fn ($q) => $q->where('imei', $c)->orWhere('serial', $c))->exists()) {
                throw ValidationException::withMessages(['items' => "{$c} đã có trong dữ liệu: hãy tìm theo IMEI này ở bước chọn thiết bị."]);
            }
        }
        $product = Product::query()->findOrFail($device['product_id']);
        if (! ($product->manage_stock_by_serial || $product->product_type === 'imei')) {
            throw ValidationException::withMessages(['items' => "{$product->name} không quản lý theo IMEI: hãy thêm như một dòng sản phẩm thường."]);
        }
        $supplierId = $device['supplier_id'] ?? $partyId ?? (TradeDeviceContext::supplierMapForProducts([$product->id])[$product->id]['id'] ?? null);

        $imei = new ProductImei();
        $imei->forceFill([
            'product_id' => $product->id, 'variant_id' => $this->variantOf($product, $device['variant_id'] ?? null)?->id, 'supplier_id' => $supplierId,
            'imei' => $code !== '' ? $code : null, 'serial' => $serial !== '' ? $serial : null,
            'status' => ProductImei::STATUS_IN_STOCK, 'condition' => 'new', 'is_used' => false,
            'cost_price' => isset($device['cost_price']) ? (float) $device['cost_price'] : (float) ($product->cost_price ?? 0),
            'sell_price' => (float) ($product->sell_price ?? 0), 'imported_at' => now(),
            'note' => 'Thêm khi gửi bảo hành / trả NCC (chưa có trong dữ liệu).',
        ])->save();

        return $imei;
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
        // Hàng không IMEI gửi NCC từ kho: nhận lại (hoặc hủy phiếu) thì trả về tồn.
        if ($doc->kind === 'supplier_warranty' && ! $doc->linked_adjustment_id) {
            foreach ($doc->items as $line) {
                if ($line->product_imei_id || ! $line->product_id) {
                    continue;
                }
                $product = Product::query()->lockForUpdate()->find($line->product_id);
                // Phiếu cũ không lưu biến thể thì lúc gửi cũng không trừ tồn, nên không cộng lại.
                if ($product && ($line->variant_id || $product->variants()->where('is_active', true)->doesntExist())) {
                    $this->addStock($product, (int) $line->quantity, null, $line->variant_id ? (int) $line->variant_id : null);
                }
            }
        }
        foreach ($doc->items as $item) {
            $imei = $item->product_imei_id ? ProductImei::query()->lockForUpdate()->find($item->product_imei_id) : null;
            if ($imei && $imei->status === TradeDeviceContext::STATUS_AT_SUPPLIER && $item->imei_status_before) {
                // Máy lỗi khách đã đổi, NCC sửa xong trả về: dùng lại được → về kho bán tiếp.
                $imei->update(['status' => $item->imei_status_before === TradeDeviceContext::STATUS_DEFECTIVE ? ProductImei::STATUS_IN_STOCK : $item->imei_status_before]);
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
        if ($doc->kind === 'supplier_warranty' && $doc->resolution !== 'supplier_refund') {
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
