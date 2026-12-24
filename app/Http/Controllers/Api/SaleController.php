<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Support\FuzzyMatcher;
use Illuminate\Http\Request;

class SaleController extends Controller
{

    /*
    |--------------------------------------------------------------------------
    | Danh sách hóa đơn
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:completed,cancelled,pending'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'in:10,20,50'],
        ]);

        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $dateFrom = (string) $request->query('date_from', '');
        $dateTo = (string) $request->query('date_to', '');
        $perPage = (int) $request->query('per_page', 10);
        if (! in_array($perPage, [10, 20, 50], true)) $perPage = 10;

        $sales = Sale::query()

            ->with([
                'customer',
                'user',
                'items.product.conversionUnit',
                'items.variant',
                'items.productImei',
            ])
            ->withReturnCredit()
            ->withSum(['customerDebtEntries as old_debt_paid' => fn ($debtQuery) => $debtQuery
                ->where('type', 'decrease')
                ->where('note', 'like', 'Trích tiền thừa hóa đơn%')], 'amount')

            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($searchQuery) use ($search): void {
                    FuzzyMatcher::applyTokens($searchQuery, $search, ['code']);
                    $searchQuery->orWhereHas('customer', fn ($customer) => FuzzyMatcher::applyTokens($customer, $search, ['full_name', 'search_text', 'phone', 'code']));
                });
            })
            ->when(in_array($status, ['completed', 'cancelled'], true), fn ($query) => $query->where('status', $status))
            ->when($status === 'pending', fn ($query) => $query->whereIn('status', ['pending', 'waiting']))
            ->when($dateFrom !== '', fn ($query) => $query->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($query) => $query->whereDate('created_at', '<=', $dateTo))

            ->latest()

            ->paginate($perPage)

            ->withQueryString();
        \App\Support\SaleReturns::attach($sales->getCollection());

        return response()->json(
            $sales
        );

    }


    /*
    |--------------------------------------------------------------------------
    | Chi tiết hóa đơn
    |--------------------------------------------------------------------------
    */

    public function show(
        Sale $sale
    ) {


        $sale->load([

            'customer',

            'user',

            'items.product.conversionUnit',

            'items.variant',

            'items.productImei',
            
            'items.gifts.product',

        ]);

        $sale->withOldDebtPaid();
        \App\Support\SaleReturns::attach([$sale]);


        return response()->json(
            $sale
        );
    }

}
