<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\TradeAdjustment;
use App\Models\TradeAdjustmentSettlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TradeAdjustmentController extends Controller
{
    private const KINDS = ['customer_return', 'supplier_return', 'customer_warranty', 'supplier_warranty', 'borrow', 'lend'];

    public function index(Request $request): Response
    {
        $kind = (string) $request->query('kind', '');
        $docs = TradeAdjustment::query()->with(['items.product:id,name,sku', 'settlements.product:id,name,sku', 'user:id,name'])
            ->when(in_array($kind, self::KINDS, true), fn ($q) => $q->where('kind', $kind))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($s) => $s->where('code', 'like', '%'.$request->query('search').'%')->orWhere('party_name', 'like', '%'.$request->query('search').'%')))
            ->latest()->paginate(20)->withQueryString();

        return Inertia::render('TradeAdjustments/Index', [
            'documents' => $docs,
            'filters' => ['kind' => $kind, 'search' => (string) $request->query('search', '')],
            'products' => Product::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku', 'stock', 'cost_price', 'sell_price']),
            'customers' => \App\Models\Customer::query()->orderBy('full_name')->get(['id', 'full_name', 'phone']),
            'suppliers' => \App\Models\Supplier::query()->orderBy('name')->get(['id', 'name', 'phone']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', self::KINDS)],
            'party_type' => ['required', 'in:customer,supplier,store'],
            'party_id' => ['required_if:party_type,customer,supplier', 'nullable', 'integer'], 'party_name' => ['required_if:party_type,store', 'nullable', 'string', 'max:190'],
            'due_date' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'], 'items.*.unit_amount' => ['required', 'numeric', 'min:0'],
            'items.*.serial_number' => ['nullable', 'string', 'max:100'],
        ]);

        $requiredParty = str_starts_with($data['kind'], 'customer_') ? 'customer' : (str_starts_with($data['kind'], 'supplier_') ? 'supplier' : 'store');
        if ($data['party_type'] !== $requiredParty) {
            throw ValidationException::withMessages(['party_type' => 'Loại đối tượng không khớp với nghiệp vụ đã chọn.']);
        }
        $partyExists = $requiredParty === 'customer'
            ? \App\Models\Customer::query()->whereKey($data['party_id'] ?? null)->exists()
            : ($requiredParty === 'supplier' ? \App\Models\Supplier::query()->whereKey($data['party_id'] ?? null)->exists() : true);
        if (! $partyExists) throw ValidationException::withMessages(['party_id' => 'Không tìm thấy khách hàng hoặc nhà cung cấp đã chọn.']);

        DB::transaction(function () use ($data): void {
            $total = collect($data['items'])->sum(fn ($row) => (float) $row['unit_amount'] * (int) $row['quantity']);
            $doc = TradeAdjustment::create([
                'code' => 'GD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)), 'kind' => $data['kind'],
                'party_type' => $data['party_type'] ?? null, 'party_id' => $data['party_id'] ?? null,
                'party_name' => $data['party_name'] ?? null, 'total_amount' => $total, 'due_date' => $data['due_date'] ?? null,
                'note' => $data['note'] ?? null, 'user_id' => auth()->id(),
            ]);
            foreach ($data['items'] as $row) {
                $product = Product::query()->lockForUpdate()->findOrFail($row['product_id']);
                $qty = (int) $row['quantity'];
                if (in_array($data['kind'], ['supplier_return', 'lend'], true) && (int) $product->stock < $qty) {
                    throw ValidationException::withMessages(['items' => "Tồn kho {$product->name} không đủ để xuất {$qty} sản phẩm."]);
                }
                $doc->items()->create(['product_id' => $product->id, 'quantity' => $qty, 'unit_amount' => $row['unit_amount'], 'line_amount' => $qty * (float) $row['unit_amount'], 'serial_number' => $row['serial_number'] ?? null]);
                if (in_array($data['kind'], ['customer_return', 'borrow'], true)) $product->increment('stock', $qty);
                if (in_array($data['kind'], ['supplier_return', 'lend'], true)) $product->decrement('stock', $qty);
            }
        });

        return back()->with('success', 'Đã tạo chứng từ. Số dư còn lại được theo dõi để quyết toán.');
    }

    public function settle(Request $request, TradeAdjustment $tradeAdjustment): RedirectResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:cash,bank,product,debt'], 'amount' => ['required', 'numeric', 'gt:0'],
            'product_id' => ['required_if:method,product', 'nullable', 'exists:products,id'],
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
                if (! $incoming && (int) $product->stock < $qty) throw ValidationException::withMessages(['quantity' => 'Tồn kho không đủ để giao sản phẩm quyết toán.']);
                $incoming ? $product->increment('stock', $qty) : $product->decrement('stock', $qty);
            }
            TradeAdjustmentSettlement::create(['trade_adjustment_id' => $doc->id, 'method' => $data['method'], 'amount' => $amount, 'product_id' => $data['product_id'] ?? null, 'quantity' => $data['quantity'] ?? null, 'note' => $data['note'] ?? null, 'user_id' => auth()->id()]);
            $doc->settled_amount = min((float) $doc->total_amount, (float) $doc->settled_amount + $amount);
            $doc->status = $doc->settled_amount + 0.005 >= $doc->total_amount ? 'settled' : 'open';
            $doc->save();
        });

        return back()->with('success', 'Đã ghi nhận quyết toán.');
    }
}
