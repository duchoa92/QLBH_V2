<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleItemGift;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ReportAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    /**
     * Trang tổng hợp Báo cáo (giao diện, dữ liệu load qua API bên dưới).
     */
    public function index(): Response
    {
        return Inertia::render('Reports/Index', [
            // Dữ liệu cho các ô lọc (danh mục, thương hiệu, nhân viên bán hàng).
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'brands' => Brand::optionsWithCategories(),
            'staff' => User::query()->orderBy('name')->get(['id', 'name']),
            // Mục báo cáo người đang đăng nhập được xem (Super Admin có thể ẩn bớt với vai trò khác).
            'visibleSections' => ReportAccess::visibleFor(auth()->user()),
            'canFilterStatus' => (bool) auth()->user()?->isSuperAdmin(),
        ]);
    }

    /** Chặn truy cập trực tiếp vào mục báo cáo đã bị Super Admin ẩn. */
    private function guard(string $section): void
    {
        abort_unless(ReportAccess::can(auth()->user(), $section), 403, 'Mục báo cáo này đã được Super Admin ẩn.');
    }

    /**
     * Trạng thái hóa đơn đưa vào thống kê: mặc định chỉ hóa đơn chưa hủy.
     * Riêng Super Admin được chọn status=cancelled (chỉ hóa đơn đã hủy) hoặc status=all (tất cả).
     */
    private function applyStatus($query, string $column): void
    {
        $status = auth()->user()?->isSuperAdmin() ? (string) request('status', '') : '';

        match ($status) {
            'cancelled' => $query->where($column, 'cancelled'),
            'all' => null,
            default => $query->where($column, '!=', 'cancelled'),
        };
    }

    /** Điều kiện khách hàng (tên/SĐT/mã) và khoảng tổng tiền áp dụng cho hóa đơn. */
    private function applySaleConditions($query, string $customerColumn, string $totalColumn): void
    {
        $customer = trim((string) request('customer', ''));
        if ($customer !== '') {
            $query->whereIn($customerColumn, Customer::withTrashed()
                ->where(fn ($sub) => $sub->where('full_name', 'like', "%{$customer}%")
                    ->orWhere('phone', 'like', "%{$customer}%")
                    ->orWhere('code', 'like', "%{$customer}%"))
                ->select('id'));
        }
        if (is_numeric(request('min_total'))) {
            $query->where($totalColumn, '>=', (float) request('min_total'));
        }
        if (is_numeric(request('max_total'))) {
            $query->where($totalColumn, '<=', (float) request('max_total'));
        }
    }

    /** Cùng điều kiện khách hàng / khoảng tiền cho phiếu sửa chữa để doanh thu nhất quán với hóa đơn. */
    private function applyRepairConditions($query, string $customerColumn, string $totalExpression): void
    {
        $customer = trim((string) request('customer', ''));
        if ($customer !== '') {
            $query->whereIn($customerColumn, Customer::withTrashed()
                ->where(fn ($sub) => $sub->where('full_name', 'like', "%{$customer}%")
                    ->orWhere('phone', 'like', "%{$customer}%")
                    ->orWhere('code', 'like', "%{$customer}%"))
                ->select('id'));
        }
        if (is_numeric(request('min_total'))) {
            $query->whereRaw("{$totalExpression} >= ?", [(float) request('min_total')]);
        }
        if (is_numeric(request('max_total'))) {
            $query->whereRaw("{$totalExpression} <= ?", [(float) request('max_total')]);
        }
    }

    /** Mức nợ: [lớn hơn, nhỏ hơn hoặc bằng] — null là không giới hạn. */
    private const DEBT_LEVELS = [
        'lt1m' => [0, 1_000_000],
        '1m_5m' => [1_000_000, 5_000_000],
        '5m_20m' => [5_000_000, 20_000_000],
        'gt20m' => [20_000_000, null],
    ];

    /**
     * Lọc theo sản phẩm / danh mục / nhân viên bán cho báo cáo lợi nhuận.
     * Truy vấn truyền vào phải đã join `products` và `sales`.
     */
    private function applyProfitFilters($query): void
    {
        $keyword = trim((string) request('search', ''));
        $categoryId = (int) request('category_id');
        $staffId = (int) request('user_id');

        if ($keyword !== '') {
            $query->where('products.name', 'like', "%{$keyword}%");
        }
        if ($categoryId > 0) {
            $query->where('products.category_id', $categoryId);
        }
        if ($staffId > 0) {
            $query->where('sales.user_id', $staffId);
        }
        if ((int) request('brand_id') > 0) {
            $query->where('products.brand_id', (int) request('brand_id'));
        }
        $this->applySaleConditions($query, 'sales.customer_id', 'sales.grand_total');
    }

    /**
     * Lấy khoảng thời gian lọc từ request (mặc định: từ đầu tháng tới hiện tại).
     */
    private function dateRange(): array
    {
        $from = request('from')
            ? Carbon::parse(request('from'))->startOfDay()
            : now()->startOfMonth();

        $to = request('to')
            ? Carbon::parse(request('to'))->endOfDay()
            : now()->endOfDay();

        return [$from, $to];
    }

    /*
    |--------------------------------------------------------------------------
    | Báo cáo doanh thu
    |--------------------------------------------------------------------------
    */
    public function revenue(): JsonResponse
    {
        $this->guard('revenue');
        [$from, $to] = $this->dateRange();

        $paymentMethod = in_array(request('payment_method'), ['cash', 'bank', 'mixed', 'card', 'debt'], true)
            ? request('payment_method') : '';
        $staffId = (int) request('user_id');

        // Nguồn thu: all (mặc định) | sales (bán hàng POS) | repair (sửa chữa đã hoàn tất/trả khách).
        $source = in_array(request('source'), ['sales', 'repair'], true) ? request('source') : 'all';
        $includeSales = $source !== 'repair';
        $includeRepair = $source !== 'sales';

        $base = Sale::query()
            ->tap(fn ($query) => $this->applyStatus($query, 'status'))
            ->tap(fn ($query) => $this->applySaleConditions($query, 'customer_id', 'grand_total'))
            ->whereBetween('created_at', [$from, $to])
            ->when($paymentMethod === 'debt', fn ($query) => $query->where('grand_total', '>', 0)->where('paid_amount', '<=', 0))
            ->when($paymentMethod !== '' && $paymentMethod !== 'debt', fn ($query) => $query->where('payment_method', $paymentMethod)->where('paid_amount', '>', 0))
            ->when($staffId > 0, fn ($query) => $query->where('user_id', $staffId));

        // Doanh thu sửa chữa tính theo ngày trả/hoàn tất, giống Dashboard.
        $repairDate = 'COALESCE(returned_at, completed_at, updated_at)';
        $repairBase = Repair::query()
            ->whereIn('status', ['done', 'returned'])
            ->whereRaw("{$repairDate} BETWEEN ? AND ?", [$from, $to])
            ->when($paymentMethod === 'debt', fn ($query) => $query->whereRaw('1 = 0'))
            ->when($paymentMethod !== '' && $paymentMethod !== 'debt', fn ($query) => $query->where('payment_method', $paymentMethod))
            ->when($staffId > 0, fn ($query) => $query->where('technician_id', $staffId))
            ->tap(fn ($query) => $this->applyRepairConditions($query, 'customer_id', 'COALESCE(final_cost, estimated_cost, 0)'));

        // Doanh thu bán hàng không gồm thuế VAT thu hộ (grand_total đã cộng VAT).
        $netSale = 'grand_total - COALESCE(tax, 0)';
        $salesRevenue = $includeSales ? (float) (clone $base)->sum(DB::raw($netSale)) : 0.0;
        $salesOrders = $includeSales ? (clone $base)->count() : 0;
        $repairRevenue = $includeRepair
            ? (float) (clone $repairBase)->selectRaw('COALESCE(SUM(COALESCE(final_cost, estimated_cost, 0)), 0) as total')->value('total')
            : 0.0;
        $repairOrders = $includeRepair ? (clone $repairBase)->count() : 0;

        // Phiếu trả / đổi hàng: hoàn tiền làm giảm doanh thu, phí giữ lại / khách bù thêm làm tăng (không lọc được theo nhân viên / hình thức).
        $tradeRevenue = ($includeSales && $staffId === 0 && $paymentMethod === '')
            ? \App\Support\TradeReturnReport::totals($from, $to)['revenue']
            : 0.0;

        $totalRevenue = $salesRevenue + $repairRevenue + $tradeRevenue;
        $totalOrders = $salesOrders + $repairOrders;

        $summary = [
            'total_revenue' => $totalRevenue,
            'total_orders' => $totalOrders,
            // Tổng giảm giá = giảm giá từng dòng + giảm giá cả hóa đơn (chiết khấu).
            'total_discount' => $includeSales ? (float) (clone $base)->sum(DB::raw('COALESCE(discount, 0) + COALESCE(invoice_discount, 0)')) : 0.0,
            'total_tax' => $includeSales ? (float) (clone $base)->sum('tax') : 0.0,
            'trade_revenue' => $tradeRevenue,
            'avg_order_value' => $totalOrders > 0
                ? round($totalRevenue / $totalOrders, 2)
                : 0,
            'sales_revenue' => $salesRevenue,
            'sales_orders' => $salesOrders,
            'repair_revenue' => $repairRevenue,
            'repair_orders' => $repairOrders,
        ];

        // Gộp theo ngày: mỗi ngày có doanh thu bán hàng, sửa chữa và tổng.
        $dailyMap = [];
        if ($includeSales) {
            foreach ((clone $base)
                ->selectRaw('DATE(created_at) as date, SUM(grand_total - COALESCE(tax, 0)) as revenue, COUNT(*) as orders')
                ->groupBy('date')->get() as $row) {
                $dailyMap[$row->date] = [
                    'date' => $row->date,
                    'sales_revenue' => (float) $row->revenue,
                    'repair_revenue' => 0.0,
                    'orders' => (int) $row->orders,
                ];
            }
        }
        if ($includeRepair) {
            foreach ((clone $repairBase)
                ->selectRaw("DATE({$repairDate}) as date, SUM(COALESCE(final_cost, estimated_cost, 0)) as revenue, COUNT(*) as orders")
                ->groupBy('date')->get() as $row) {
                $dailyMap[$row->date] ??= ['date' => $row->date, 'sales_revenue' => 0.0, 'repair_revenue' => 0.0, 'orders' => 0];
                $dailyMap[$row->date]['repair_revenue'] = (float) $row->revenue;
                $dailyMap[$row->date]['orders'] += (int) $row->orders;
            }
        }
        if ($tradeRevenue !== 0.0 || ($includeSales && $staffId === 0 && $paymentMethod === '')) {
            foreach (\App\Support\TradeReturnReport::daily($from, $to) as $date => $t) {
                $dailyMap[$date] ??= ['date' => $date, 'sales_revenue' => 0.0, 'repair_revenue' => 0.0, 'orders' => 0];
                $dailyMap[$date]['sales_revenue'] += $t['revenue'];
            }
        }
        ksort($dailyMap);
        $daily = collect($dailyMap)->map(fn ($row) => $row + ['revenue' => $row['sales_revenue'] + $row['repair_revenue']])->values();

        // Theo phương thức thanh toán: gộp hóa đơn bán hàng và phiếu sửa chữa.
        $paymentMap = [];
        if ($includeSales) {
            // Tránh GROUP BY cùng một biểu thức CASE trong SELECT/GROUP BY:
            // một số phiên bản MariaDB/MySQL trên máy chủ từ chối truy vấn này.
            // Tách nợ toàn phần khỏi các giao dịch còn lại để chỉ group theo cột thật.
            $regularSales = (clone $base)
                ->where(function ($query) {
                    $query->where('grand_total', '<=', 0)
                        ->orWhere('paid_amount', '>', 0)
                        ->orWhereNull('paid_amount');
                })
                ->selectRaw('payment_method, SUM(grand_total - COALESCE(tax, 0)) as revenue, COUNT(*) as orders')
                ->groupBy('payment_method')->get();

            foreach ($regularSales as $row) {
                $key = $row->payment_method ?: 'cash';
                $paymentMap[$key] = ['payment_method' => $key, 'revenue' => (float) $row->revenue, 'orders' => (int) $row->orders];
            }

            $debtSales = (clone $base)
                ->where('grand_total', '>', 0)
                ->where('paid_amount', '<=', 0)
                ->selectRaw("'debt' as payment_method, SUM(grand_total - COALESCE(tax, 0)) as revenue, COUNT(*) as orders")
                ->first();

            if ($debtSales && (int) $debtSales->orders > 0) {
                $paymentMap['debt'] = ['payment_method' => 'debt', 'revenue' => (float) $debtSales->revenue, 'orders' => (int) $debtSales->orders];
            }
        }
        if ($includeRepair) {
            foreach ((clone $repairBase)
                ->selectRaw('payment_method, SUM(COALESCE(final_cost, estimated_cost, 0)) as revenue, COUNT(*) as orders')
                ->groupBy('payment_method')->get() as $row) {
                $key = $row->payment_method ?: 'cash';
                $paymentMap[$key] ??= ['payment_method' => $key, 'revenue' => 0.0, 'orders' => 0];
                $paymentMap[$key]['revenue'] += (float) $row->revenue;
                $paymentMap[$key]['orders'] += (int) $row->orders;
            }
        }
        $byPaymentMethod = collect($paymentMap)->sortByDesc('revenue')->values();

        return response()->json([
            'summary' => $summary,
            'daily' => $daily,
            'by_payment_method' => $byPaymentMethod,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Báo cáo hàng bán chạy / bán chậm
    |--------------------------------------------------------------------------
    */
    public function bestSellers(): JsonResponse
    {
        $this->guard('best-sellers');
        [$from, $to] = $this->dateRange();

        $limit = in_array((int) request('limit', 10), [10, 20, 50], true) ? (int) request('limit', 10) : 10;
        $order = request('order', 'best'); // best | worst

        $items = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->tap(fn ($query) => $this->applyStatus($query, 'sales.status'))
            ->whereBetween('sales.created_at', [$from, $to])
            ->when(trim((string) request('search', '')) !== '', function ($query) {
                $keyword = trim((string) request('search'));
                $query->where(fn ($sub) => $sub
                    ->where('products.name', 'like', "%{$keyword}%")
                    ->orWhere('products.sku', 'like', "%{$keyword}%"));
            })
            ->when((int) request('category_id') > 0, fn ($query) => $query->where('products.category_id', (int) request('category_id')))
            ->when((int) request('brand_id') > 0, fn ($query) => $query->where('products.brand_id', (int) request('brand_id')))
            ->when((int) request('user_id') > 0, fn ($query) => $query->where('sales.user_id', (int) request('user_id')))
            ->tap(fn ($query) => $this->applySaleConditions($query, 'sales.customer_id', 'sales.grand_total'))
            ->selectRaw('
                products.id,
                products.name,
                products.sku,
                products.image,
                products.stock,
                SUM(sale_items.quantity) as qty_sold,
                SUM(sale_items.subtotal) as revenue
            ')
            ->groupBy('products.id', 'products.name', 'products.sku', 'products.image', 'products.stock')
            ->orderBy('qty_sold', $order === 'worst' ? 'asc' : 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $row->image_url = $row->image ? asset('storage/' . $row->image) : null;
                return $row;
            });

        return response()->json([
            'items' => $items,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Báo cáo tồn kho
    |--------------------------------------------------------------------------
    */
    public function inventory(): JsonResponse
    {
        $this->guard('inventory');
        $alertsEnabled = filter_var(setting('inventory_alert_enabled', true), FILTER_VALIDATE_BOOLEAN);
        $defaultThreshold = max(0, (int) setting('inventory_alert_threshold', 5));
        $lowStock = function ($query) use ($defaultThreshold) {
            $query->where(function ($conditions) use ($defaultThreshold) {
                $conditions->where(function ($explicit) {
                    $explicit->where('alert_stock', '>', 0)->whereColumn('stock', '<=', 'alert_stock');
                });
                if ($defaultThreshold > 0) {
                    $conditions->orWhere(function ($fallback) use ($defaultThreshold) {
                        $fallback->where('alert_stock', 0)->where('stock', '<=', $defaultThreshold);
                    });
                }
            });
        };
        $query = Product::query()->where('is_active', true);

        $stockStatus = in_array(request('stock_status'), ['low', 'out', 'in'], true) ? request('stock_status') : '';
        if (request()->boolean('low_stock') || $stockStatus === 'low') {
            $alertsEnabled ? $query->where($lowStock) : $query->whereRaw('1 = 0');
        } elseif ($stockStatus === 'out') {
            $query->where('stock', '<=', 0);
        } elseif ($stockStatus === 'in') {
            $query->where('stock', '>', 0);
        }

        if ((int) request('category_id') > 0) {
            $query->where('category_id', (int) request('category_id'));
        }
        if ((int) request('brand_id') > 0) {
            $query->where('brand_id', (int) request('brand_id'));
        }

        if (request('search')) {
            $keyword = request('search');

            $query->where(function ($sub) use ($keyword) {
                $sub->where('name', 'like', "%{$keyword}%")
                    ->orWhere('sku', 'like', "%{$keyword}%")
                    ->orWhere('model', 'like', "%{$keyword}%")
                    ->orWhere('search_text', 'like', '%' . \App\Models\Product::normalizeSearch((string) $keyword) . '%')
                    ->orWhereHas('variants', fn ($variantQuery) => $variantQuery
                        ->where('barcode', 'like', "%{$keyword}%")
                        ->orWhere('sku', 'like', "%{$keyword}%"));
            });
        }

        $products = $query
            ->with(['category:id,name', 'brand:id,name'])
            ->select('id', 'category_id', 'brand_id', 'name', 'sku', 'image', 'stock', 'alert_stock', 'cost_price', 'sell_price')
            ->orderBy('stock')
            ->paginate(20)
            ->withQueryString();

        // Giá trị tồn theo giá vốn thực: lô FIFO cho hàng thường, giá vốn từng máy cho IMEI.
        // products.cost_price chỉ là giá nhập gần nhất nên chỉ dùng cho phần tồn chưa thuộc lô nào.
        $stockValues = $this->stockValuesFor($products->getCollection()->pluck('id')->all());
        $products->through(function ($product) use ($stockValues) {
            $product->stock_value = (float) ($stockValues[$product->id] ?? 0);
            return $product;
        });

        $activeProducts = Product::where('is_active', true);

        $summary = [
            'total_products' => (clone $activeProducts)->count(),
            'total_stock_qty' => (int) (clone $activeProducts)->sum('stock'),
            'total_stock_value' => $this->totalStockValue(),
            'low_stock_count' => $alertsEnabled ? (clone $activeProducts)->where($lowStock)->count() : 0,
        ];

        return response()->json([
            'products' => $products,
            'summary' => $summary,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Báo cáo công nợ (khách hàng / nhà cung cấp)
    |--------------------------------------------------------------------------
    */
    public function debts(): JsonResponse
    {
        $this->guard('debts');
        $type = request('type', 'customer'); // customer | supplier
        $keyword = trim((string) request('search', ''));
        $level = array_key_exists((string) request('level'), self::DEBT_LEVELS) ? (string) request('level') : '';
        $applyLevel = function ($query) use ($level) {
            if ($level === '') {
                return;
            }
            [$min, $max] = self::DEBT_LEVELS[$level];
            $query->where('debt_balance', '>', $min);
            if ($max !== null) {
                $query->where('debt_balance', '<=', $max);
            }
        };

        if ($type === 'supplier') {
            $query = Supplier::query()->where('debt_balance', '>', 0);

            if ($keyword !== '') {
                $query->where(fn ($sub) => $sub
                    ->where('name', 'like', "%{$keyword}%")
                    ->orWhere('code', 'like', "%{$keyword}%")
                    ->orWhere('phone', 'like', "%{$keyword}%"));
            }
            $applyLevel($query);

            $items = $query
                ->select('id', 'code', 'name', 'phone', 'debt_balance')
                ->orderByDesc('debt_balance')
                ->paginate(20)
                ->withQueryString();

            $summary = [
                'total_debt' => (float) Supplier::sum('debt_balance'),
                'count' => Supplier::where('debt_balance', '>', 0)->count(),
            ];

            return response()->json([
                'items' => $items,
                'summary' => $summary,
            ]);
        }

        $query = Customer::query()->where('debt_balance', '>', 0);

        if ($keyword !== '') {
            $query->where(fn ($sub) => $sub
                ->where('full_name', 'like', "%{$keyword}%")
                ->orWhere('code', 'like', "%{$keyword}%")
                ->orWhere('phone', 'like', "%{$keyword}%"));
        }
        $applyLevel($query);

        $items = $query
            ->select('id', 'code', 'full_name', 'phone', 'debt_balance')
            ->orderByDesc('debt_balance')
            ->paginate(20)
            ->withQueryString();

        $summary = [
            'total_debt' => (float) Customer::sum('debt_balance'),
            'count' => Customer::where('debt_balance', '>', 0)->count(),
        ];

        return response()->json([
            'items' => $items,
            'summary' => $summary,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Báo cáo lợi nhuận
    |--------------------------------------------------------------------------
    */
    /**
     * Doanh thu bán hàng trong báo cáo lợi nhuận đã trừ giảm giá cả hóa đơn (phân bổ theo tỉ lệ thành tiền từng dòng).
     * sale_items.subtotal mới chỉ trừ giảm giá theo dòng.
     */
    public function profit(): JsonResponse
    {
        $this->guard('profit');
        [$from, $to] = $this->dateRange();
        $source = in_array(request('source'), ['sales', 'repair'], true) ? request('source') : 'all';

        $base = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->tap(fn ($query) => $this->applyStatus($query, 'sales.status'))
            ->whereBetween('sales.created_at', [$from, $to])
            ->tap(fn ($query) => $this->applyProfitFilters($query))
            ->when($source === 'repair', fn ($query) => $query->whereRaw('1 = 0'));

        $summaryRow = (clone $base)
            ->selectRaw('
                COALESCE(SUM((sale_items.subtotal - COALESCE(COALESCE(sales.invoice_discount, 0) * sale_items.subtotal / NULLIF(sales.subtotal - sales.discount, 0), 0))), 0) as revenue,
                COALESCE(SUM((CASE WHEN sale_items.unit_cost IS NOT NULL THEN sale_items.unit_cost * sale_items.quantity ELSE COALESCE(sale_items.base_quantity, sale_items.quantity) * products.cost_price END)), 0) as cost,
                COALESCE(SUM(sale_items.quantity), 0) as qty
            ')
            ->first();

        // Repair revenue is the amount charged to the customer; part cost is the
        // FIFO cost captured when the parts left stock, plus labor/surcharge revenue.
        $repairDate = 'COALESCE(returned_at, completed_at, updated_at)';
        $repairs = Repair::query()
            ->whereIn('status', ['done', 'returned'])
            ->whereRaw("{$repairDate} BETWEEN ? AND ?", [$from, $to])
            ->when($source === 'sales', fn ($query) => $query->whereRaw('1 = 0'))
            ->when((int) request('user_id') > 0, fn ($query) => $query->where('technician_id', (int) request('user_id')))
            ->tap(fn ($query) => $this->applyRepairConditions($query, 'customer_id', 'COALESCE(final_cost, estimated_cost, 0)'));
        $repairRevenue = (float) (clone $repairs)->sum(DB::raw('COALESCE(final_cost, estimated_cost, 0)'));
        $repairPartBase = DB::table('repair_parts')
            ->join('repairs', 'repairs.id', '=', 'repair_parts.repair_id')
            // leftJoin: linh kiện ngoài kho (product_id null) vẫn phải vào giá vốn (= giá thu) để không sinh lãi.
            ->leftJoin('products', 'products.id', '=', 'repair_parts.product_id')
            ->whereIn('repairs.status', ['done', 'returned'])
            // Phiếu đã xóa vẫn còn dòng linh kiện/quà tặng: không được tính vốn của chúng.
            ->whereNull('repairs.deleted_at')
            ->whereRaw("COALESCE(repairs.returned_at, repairs.completed_at, repairs.updated_at) BETWEEN ? AND ?", [$from, $to])
            ->when($source === 'sales', fn ($query) => $query->whereRaw('1 = 0'))
            ->when((int) request('user_id') > 0, fn ($query) => $query->where('repairs.technician_id', (int) request('user_id')))
            ->tap(fn ($query) => $this->applyRepairConditions($query, 'repairs.customer_id', 'COALESCE(repairs.final_cost, repairs.estimated_cost, 0)'))
            ->when(trim((string) request('search', '')) !== '', fn ($query) => $query->where('products.name', 'like', '%' . trim((string) request('search')) . '%'))
            ->when((int) request('category_id') > 0, fn ($query) => $query->where('products.category_id', (int) request('category_id')))
            ->when((int) request('brand_id') > 0, fn ($query) => $query->where('products.brand_id', (int) request('brand_id')));
        // Doanh thu từng dòng linh kiện = thành tiền trừ phần giảm giá / được bảo hành của phiếu, chia theo tỉ lệ.
        $repairGross = 'COALESCE(repairs.parts_total, 0) + COALESCE(repairs.labor_cost, 0) + COALESCE(repairs.surcharge, 0)';
        $partRevenue = "repair_parts.subtotal * (CASE WHEN COALESCE(repairs.final_cost, 0) < ({$repairGross}) THEN COALESCE(repairs.final_cost, 0) * 1.0 / ({$repairGross}) ELSE 1 END)";
        $filtersParts = trim((string) request('search', '')) !== '' || (int) request('category_id') > 0 || (int) request('brand_id') > 0;
        $repairCost = (float) (clone $repairPartBase)->sum(DB::raw('repair_parts.cost_price * repair_parts.quantity'));
        $repairRevenue = (float) $repairRevenue;
        // When filtering by product/category, attribute only the matching part revenue.
        if ($filtersParts) {
            $repairRevenue = (float) (clone $repairPartBase)->sum(DB::raw($partRevenue));
        }

        // Phiếu trả / đổi hàng khách chỉ cộng vào báo cáo tổng (không lọc theo sản phẩm / danh mục / nhân viên vì không gán được).
        $hasDetailFilter = trim((string) request('search', '')) !== '' || (int) request('category_id') > 0 || (int) request('brand_id') > 0 || (int) request('user_id') > 0;
        $tradeOn = $source !== 'repair' && ! $hasDetailFilter;
        $tradeTotals = $tradeOn ? \App\Support\TradeReturnReport::totals($from, $to) : ['revenue' => 0.0, 'cost' => 0.0];
        // Phụ phí thu thêm trên hóa đơn là thu nhập (VAT thu hộ thì không tính).
        $extraFeeBase = Sale::query()
            ->tap(fn ($query) => $this->applyStatus($query, 'status'))
            ->whereBetween('created_at', [$from, $to])
            ->when($source === 'repair' || $hasDetailFilter, fn ($query) => $query->whereRaw('1 = 0'));
        $extraFee = (float) (clone $extraFeeBase)->sum('extra_fee');
        $revenue = (float) $summaryRow->revenue + $repairRevenue + $tradeTotals['revenue'] + $extraFee;
        // Chi phí hoạt động (điện nước, mặt bằng, lương...) đã chi trong kỳ: trừ vào lợi nhuận ròng.
        $expenseBase = \App\Models\Expense::query()
            ->where('status', 'paid')
            ->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])
            ->when($hasDetailFilter, fn ($query) => $query->whereRaw('1 = 0'));
        $expenses = (float) (clone $expenseBase)->sum('amount');
        $giftCost = SaleItemGift::query()
            ->join('sale_items', 'sale_items.id', '=', 'sale_item_gifts.sale_item_id')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_item_gifts.product_id')
            ->tap(fn ($query) => $this->applyStatus($query, 'sales.status'))
            ->whereBetween('sales.created_at', [$from, $to])
            ->when($source === 'repair', fn ($query) => $query->whereRaw('1 = 0'))
            ->tap(fn ($query) => $this->applyProfitFilters($query))
            ->selectRaw('COALESCE(SUM((CASE WHEN sale_item_gifts.unit_cost IS NOT NULL THEN sale_item_gifts.unit_cost * sale_item_gifts.quantity ELSE COALESCE(sale_item_gifts.base_quantity, sale_item_gifts.quantity) * products.cost_price END)), 0) as cost')
            ->value('cost');
        $cost = (float) $summaryRow->cost + (float) $giftCost + $repairCost + $tradeTotals['cost'];
        $grossProfit = $revenue - $cost;
        $profit = $grossProfit - $expenses;

        $giftCostsByDay = SaleItemGift::query()
            ->join('sale_items', 'sale_items.id', '=', 'sale_item_gifts.sale_item_id')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_item_gifts.product_id')
            ->tap(fn ($query) => $this->applyStatus($query, 'sales.status'))
            ->whereBetween('sales.created_at', [$from, $to])
            ->when($source === 'repair', fn ($query) => $query->whereRaw('1 = 0'))
            ->tap(fn ($query) => $this->applyProfitFilters($query))
            ->selectRaw('DATE(sales.created_at) as date, SUM((CASE WHEN sale_item_gifts.unit_cost IS NOT NULL THEN sale_item_gifts.unit_cost * sale_item_gifts.quantity ELSE COALESCE(sale_item_gifts.base_quantity, sale_item_gifts.quantity) * products.cost_price END)) as cost')
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        $daily = (clone $base)
            ->selectRaw('
                DATE(sales.created_at) as date,
                SUM((sale_items.subtotal - COALESCE(COALESCE(sales.invoice_discount, 0) * sale_items.subtotal / NULLIF(sales.subtotal - sales.discount, 0), 0))) as revenue,
                SUM((CASE WHEN sale_items.unit_cost IS NOT NULL THEN sale_items.unit_cost * sale_items.quantity ELSE COALESCE(sale_items.base_quantity, sale_items.quantity) * products.cost_price END)) as cost
            ')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->map(function ($row) use ($giftCostsByDay) {
                $row->revenue = (float) $row->revenue;
                $row->cost = (float) $row->cost + (float) ($giftCostsByDay[$row->date]->cost ?? 0);
                $row->profit = $row->revenue - $row->cost;
                return $row;
            });

        $repairDaily = (clone $repairs)
            ->selectRaw("DATE({$repairDate}) as date, SUM(COALESCE(final_cost, estimated_cost, 0)) as revenue")
            ->groupBy('date')->get()->keyBy('date');
        $repairCostDaily = (clone $repairPartBase)
            ->selectRaw("DATE(COALESCE(repairs.returned_at, repairs.completed_at, repairs.updated_at)) as date, SUM(repair_parts.cost_price * repair_parts.quantity) as cost")
            ->groupBy('date')->get()->keyBy('date');
        if ($filtersParts) {
            $repairDaily = (clone $repairPartBase)->selectRaw("DATE(COALESCE(repairs.returned_at, repairs.completed_at, repairs.updated_at)) as date, SUM({$partRevenue}) as revenue")->groupBy('date')->get()->keyBy('date');
        }
        foreach ($repairDaily as $date => $repairRow) {
            $row = $daily->firstWhere('date', $date);
            if ($row) {
                $row->revenue += (float) $repairRow->revenue;
                $row->cost += (float) ($repairCostDaily[$date]->cost ?? 0);
                $row->profit = $row->revenue - $row->cost;
            } else {
                $daily->push((object) ['date' => $date, 'revenue' => (float) $repairRow->revenue, 'cost' => (float) ($repairCostDaily[$date]->cost ?? 0), 'profit' => (float) $repairRow->revenue - (float) ($repairCostDaily[$date]->cost ?? 0)]);
            }
        }
        if ($tradeOn) {
            foreach (\App\Support\TradeReturnReport::daily($from, $to) as $date => $t) {
                $row = $daily->firstWhere('date', $date);
                if ($row) {
                    $row->revenue += $t['revenue'];
                    $row->cost += $t['cost'];
                    $row->profit = $row->revenue - $row->cost;
                } else {
                    $daily->push((object) ['date' => $date, 'revenue' => $t['revenue'], 'cost' => $t['cost'], 'profit' => $t['revenue'] - $t['cost']]);
                }
            }
        }
        // Phụ phí và chi phí hoạt động theo ngày.
        $extraFeeDaily = (clone $extraFeeBase)->selectRaw('DATE(created_at) as date, SUM(extra_fee) as fee')->groupBy('date')->pluck('fee', 'date');
        $expenseDaily = (clone $expenseBase)->selectRaw('DATE(expense_date) as date, SUM(amount) as total')->groupBy('date')->pluck('total', 'date');
        foreach ($extraFeeDaily->keys()->merge($expenseDaily->keys())->unique() as $date) {
            $row = $daily->firstWhere('date', $date);
            if (! $row) {
                $row = (object) ['date' => $date, 'revenue' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
                $daily->push($row);
            }
            $row->revenue += (float) ($extraFeeDaily[$date] ?? 0);
            $row->expense = (float) ($expenseDaily[$date] ?? 0);
            $row->profit = $row->revenue - $row->cost - $row->expense;
        }
        $daily = $daily->sortBy('date')->values();

        $byProduct = (clone $base)
            ->selectRaw('
                products.id,
                products.name,
                SUM(sale_items.quantity) as qty_sold,
                SUM((sale_items.subtotal - COALESCE(COALESCE(sales.invoice_discount, 0) * sale_items.subtotal / NULLIF(sales.subtotal - sales.discount, 0), 0))) as revenue,
                SUM((CASE WHEN sale_items.unit_cost IS NOT NULL THEN sale_items.unit_cost * sale_items.quantity ELSE COALESCE(sale_items.base_quantity, sale_items.quantity) * products.cost_price END)) as cost
            ')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('revenue')
            // Không cắt top 15 ở đây: phải gộp đủ linh kiện sửa và quà tặng rồi mới cắt.
            ->get()
            ->keyBy('id');

        $giftCostsByProduct = SaleItemGift::query()
            ->join('sale_items', 'sale_items.id', '=', 'sale_item_gifts.sale_item_id')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_item_gifts.product_id')
            ->tap(fn ($query) => $this->applyStatus($query, 'sales.status'))
            ->whereBetween('sales.created_at', [$from, $to])
            ->when($source === 'repair', fn ($query) => $query->whereRaw('1 = 0'))
            ->tap(fn ($query) => $this->applyProfitFilters($query))
            ->selectRaw('products.id, products.name, SUM(sale_item_gifts.quantity) as qty_sold, SUM((CASE WHEN sale_item_gifts.unit_cost IS NOT NULL THEN sale_item_gifts.unit_cost * sale_item_gifts.quantity ELSE COALESCE(sale_item_gifts.base_quantity, sale_item_gifts.quantity) * products.cost_price END)) as cost')
            ->groupBy('products.id', 'products.name')
            ->get();

        $repairPartsByProduct = (clone $repairPartBase)
            ->whereNotNull('repair_parts.product_id')
            ->selectRaw('products.id, products.name, SUM(repair_parts.quantity) as qty_sold, SUM(' . $partRevenue . ') as revenue, SUM(repair_parts.cost_price * repair_parts.quantity) as cost')
            ->groupBy('products.id', 'products.name')->get();

        foreach ($repairPartsByProduct as $repairRow) {
            if ($byProduct->has($repairRow->id)) {
                $byProduct[$repairRow->id]->revenue = (float) $byProduct[$repairRow->id]->revenue + (float) $repairRow->revenue;
                $byProduct[$repairRow->id]->cost = (float) $byProduct[$repairRow->id]->cost + (float) $repairRow->cost;
                $byProduct[$repairRow->id]->qty_sold = (int) $byProduct[$repairRow->id]->qty_sold + (int) $repairRow->qty_sold;
            } else {
                $byProduct->put($repairRow->id, (object) ['id' => $repairRow->id, 'name' => $repairRow->name, 'qty_sold' => (int) $repairRow->qty_sold, 'revenue' => (float) $repairRow->revenue, 'cost' => (float) $repairRow->cost]);
            }
        }

        foreach ($giftCostsByProduct as $giftRow) {
            if ($byProduct->has($giftRow->id)) {
                $byProduct[$giftRow->id]->cost = (float) $byProduct[$giftRow->id]->cost + (float) $giftRow->cost;
                $byProduct[$giftRow->id]->qty_sold = (int) $byProduct[$giftRow->id]->qty_sold + (int) $giftRow->qty_sold;
            } else {
                $byProduct->put($giftRow->id, (object) [
                    'id' => $giftRow->id,
                    'name' => $giftRow->name,
                    'qty_sold' => (int) $giftRow->qty_sold,
                    'revenue' => 0.0,
                    'cost' => (float) $giftRow->cost,
                ]);
            }
        }

        $byProduct = $byProduct->map(function ($row) {
                $row->revenue = (float) $row->revenue;
                $row->cost = (float) $row->cost;
                $row->profit = $row->revenue - $row->cost;
                return $row;
            })
            ->sortByDesc('revenue')
            ->take(15)
            ->values();

        return response()->json([
            'summary' => [
                'revenue' => $revenue,
                'cost' => $cost,
                'gross_profit' => $grossProfit,
                'expenses' => $expenses,
                'profit' => $profit,
                'qty_sold' => (int) $summaryRow->qty,
                'margin_percent' => $revenue > 0
                    ? round($profit / $revenue * 100, 2)
                    : 0,
            ],
            'daily' => $daily,
            'by_product' => $byProduct,
        ]);
    }
    /** @param  array<int, int>  $productIds  @return array<int, float> */
    private function stockValuesFor(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $batches = DB::table('product_stock_batches')
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, SUM(remaining_quantity) as qty, SUM(remaining_quantity * cost_price) as value')
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $imeis = DB::table('product_imeis')
            ->whereNull('deleted_at')
            ->whereIn('product_id', $productIds)
            ->where('status', 'in_stock')
            ->selectRaw('product_id, SUM(COALESCE(cost_price, 0)) as value')
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $values = [];
        foreach (DB::table('products')->whereIn('id', $productIds)->get(['id', 'stock', 'cost_price', 'manage_stock_by_serial', 'product_type']) as $product) {
            if ($product->manage_stock_by_serial || $product->product_type === 'imei') {
                $values[$product->id] = (float) ($imeis[$product->id]->value ?? 0);
                continue;
            }

            $batchQty = (int) ($batches[$product->id]->qty ?? 0);
            $values[$product->id] = (float) ($batches[$product->id]->value ?? 0)
                + max(0, (int) $product->stock - $batchQty) * (float) $product->cost_price;
        }

        return $values;
    }

    private function totalStockValue(): float
    {
        $batchValue = (float) DB::table('product_stock_batches as b')
            ->join('products as p', 'p.id', '=', 'b.product_id')
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at')
            ->sum(DB::raw('b.remaining_quantity * b.cost_price'));

        $imeiValue = (float) DB::table('product_imeis as i')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('i.deleted_at')
            ->where('i.status', 'in_stock')
            ->sum(DB::raw('COALESCE(i.cost_price, 0)'));

        $uncoveredValue = (float) DB::table('products as p')
            ->leftJoinSub(
                DB::table('product_stock_batches')->selectRaw('product_id, SUM(remaining_quantity) as qty')->groupBy('product_id'),
                'b',
                'b.product_id',
                '=',
                'p.id'
            )
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at')
            ->where('p.manage_stock_by_serial', false)
            ->where('p.product_type', '!=', 'imei')
            ->sum(DB::raw('CASE WHEN p.stock > COALESCE(b.qty, 0) THEN (p.stock - COALESCE(b.qty, 0)) * p.cost_price ELSE 0 END'));

        return $batchValue + $imeiValue + $uncoveredValue;
    }
}
