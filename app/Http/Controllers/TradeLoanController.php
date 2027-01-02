<?php

namespace App\Http\Controllers;

use App\Models\TradeAdjustment;
use App\Services\TradeLoanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Vay / mượn hàng: lập phiếu (nhập / xuất kho), trả bằng tiền hoặc bằng hàng. */
class TradeLoanController extends Controller
{
    public function __construct(private readonly TradeLoanService $loans)
    {
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:borrow,lend'],
            'party_type' => ['required', 'in:supplier,store'],
            'party_id' => ['required_if:party_type,supplier', 'nullable', 'integer'],
            'party_name' => ['required_if:party_type,store', 'nullable', 'string', 'max:190'],
            'due_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_amount' => ['required', 'numeric', 'min:0'],
            'items.*.sell_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.codes' => ['nullable', 'array', 'max:500'],
            'items.*.codes.*' => ['string', 'max:100'],
            'items.*.imei_ids' => ['nullable', 'array', 'max:500'],
            'items.*.imei_ids.*' => ['integer'],
        ]);

        $doc = $this->loans->create($data);

        return back()->with('success', "Đã lập phiếu {$doc->code}. Kho đã được cập nhật.");
    }

    public function settle(Request $request, TradeAdjustment $tradeAdjustment): RedirectResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:cash,bank,product'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'note' => ['nullable', 'string', 'max:1000'],
            'product_id' => ['required_if:method,product', 'nullable', 'integer', 'exists:products,id'],
            'variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'imei_ids' => ['nullable', 'array', 'max:500'],
            'imei_ids.*' => ['integer'],
            'codes' => ['nullable', 'array', 'max:500'],
            'codes.*' => ['string', 'max:100'],
        ]);

        $this->loans->settle($tradeAdjustment, $data);

        return back()->with('success', 'Đã ghi nhận trả hàng / trả tiền.');
    }

    public function addImeis(Request $request, TradeAdjustment $tradeAdjustment): RedirectResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer'],
            'codes' => ['required', 'array', 'min:1', 'max:500'],
            'codes.*' => ['string', 'max:100'],
            'variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
        ]);

        $this->loans->addMissingImeis($tradeAdjustment, (int) $data['item_id'], $data['codes'], isset($data['variant_id']) ? (int) $data['variant_id'] : null);

        return back()->with('success', 'Đã bổ sung IMEI, máy đã bán được ở POS.');
    }
}
