<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\RepairRequest;
use App\Models\Repair;
use App\Models\RepairImage;
use App\Models\WorkShift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Response;
use App\Models\RepairTimeline;
use App\Models\Customer;
use App\Models\CustomerDevice;
use App\Models\CustomerDebt;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductVariant;
use App\Models\RepairPart;
use App\Services\Stock\ImeiStockSynchronizer;
use App\Services\Stock\StockBatchAllocator;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Support\NotificationRecipients;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Carbon;

class RepairController extends Controller
{
    /**
     * Danh sách phiếu sửa.
     */
    public function index(
        Request $request
        ): Response|JsonResponse {

        $search = trim(
            (string) $request->input(
                'search'
            )
        );

        $status = trim(
            (string) $request->input(
                'status'
            )
        );

        $validDate = static fn ($value): ?string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
        $dateFrom = $validDate($request->input('date_from'));
        $dateTo = $validDate($request->input('date_to'));
        $sortBy = in_array($request->input('sort_by'), ['code', 'device_name', 'status', 'created_at'], true)
            ? $request->input('sort_by') : 'created_at';
        $sortOrder = $request->input('sort_order') === 'asc' ? 'asc' : 'desc';
        $perPage = in_array((int) $request->query('per_page', 20), [10, 20, 50, 100], true)
            ? (int) $request->query('per_page', 20) : 20;
        $createdRepairId = (int) $request->query('created_repair_id', 0);
        $openRepairId = (int) $request->query('open_repair', 0);
        $statusCounts = Repair::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $repairs = Repair::query()

            ->with(['customer', 'images', 'technician', 'timelines.user', 'timelines.images', 'parts'])

            ->when(

                $search !== '',

                function ($query) use ($search): void {

                    $query->where(

                        function ($q) use ($search): void {

                            $q

                                ->where(
                                    'code',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'imei',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'device_name',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhereRaw('CAST(issue AS CHAR) LIKE ?', ["%{$search}%"])

                                ->orWhere(
                                    'issue',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhereHas(

                                    'customer',

                                    function ($customerQuery)
                                    use ($search): void {

                                        $customerQuery

                                            ->where(
                                                'full_name',
                                                'like',
                                                "%{$search}%"
                                            )

                                            ->orWhere(
                                                'phone',
                                                'like',
                                                "%{$search}%"
                                            )

                                            ->orWhere(
                                                'cccd',
                                                'like',
                                                "%{$search}%"
                                            );
                                    }
                                );
                        }
                    );
                }
            )

            ->when(

                $status !== '',

                function ($query) use ($status): void {

                    $query->where(
                        'status',
                        $status
                    );
                }
            )

            ->when($openRepairId > 0, fn ($query) => $query->whereKey($openRepairId))

            ->when($dateFrom, fn ($query) => $query->where('created_at', '>=', $dateFrom . ' 00:00:00'))
            ->when($dateTo, fn ($query) => $query->where('created_at', '<=', $dateTo . ' 23:59:59'))
            ->orderBy($sortBy, $sortOrder)

            ->paginate($perPage)

            ->through(function ($repair): array {
                $latestTimeline = $repair->timelines->first();

                return [

                'id' => $repair->id,

                'code' => $repair->code,

                'customer' => [

                    'id' =>
                        $repair->customer?->id,

                    'name' =>
                        $repair->customer?->full_name,

                    'phone' =>
                        $repair->customer?->phone,

                    'identity_card' =>
                        $repair->customer?->cccd,
                    'debt_balance' => (float) ($repair->customer?->debt_balance ?? 0),
                ],

                'device_name' =>
                    $repair->device_name,

                'model' => $repair->model,

                'intake_type' => $repair->intake_type ?: 'repair',
                'warranty_source_type' => $repair->warranty_source_type,
                'warranty_source_id' => $repair->warranty_source_id,
                'warranty_expires_at' => $repair->warranty_expires_at,
                'warranty_status' => $repair->warranty_status,
                'warranty_decline_reason' => $repair->warranty_decline_reason,
                'warranty_covered_amount' => (float) ($repair->warranty_covered_amount ?? 0),
                'repair_warranty_days' => (int) ($repair->repair_warranty_days ?? 0),
                'repair_warranty_expires_at' => $repair->repair_warranty_expires_at,
                'repair_warranty_voided_at' => $repair->repair_warranty_voided_at,
                'repair_warranty_void_reason' => $repair->repair_warranty_void_reason,

                'contact_phone' => $repair->contact_phone,

                'serial' => $repair->serial,
                'screen_lock_type' => $repair->screen_lock_type,
                'has_device_password' => filled($repair->getRawOriginal('screen_password'))
                    || filled($repair->getRawOriginal('screen_pattern'))
                    || filled($repair->getRawOriginal('account_password')),

                'repair_request' => $repair->repair_request,

                'issue' => $repair->issue,

                'estimated_cost' => $repair->estimated_cost,

                'final_cost' => $repair->final_cost,
                'discount_amount' => $repair->discount_amount,
                'parts_total' => $repair->parts_total,
                'labor_cost' => $repair->labor_cost,
                'surcharge' => $repair->surcharge,
                'paid_amount' => $repair->paid_amount,
                'change_amount' => $repair->change_amount,
                'payment_method' => $repair->payment_method,
                'payment_note' => $repair->payment_note,
                'parts' => $repair->parts->map(fn ($part) => [
                    'id' => $part->id,
                    'product_name' => $part->product_name,
                    'sku' => $part->sku,
                    'quantity' => $part->quantity,
                    'unit_price' => (float) $part->unit_price,
                    'subtotal' => (float) $part->subtotal,
                ]),

                'note' => $repair->note,

                'accessories' => $repair->accessories,

                'technician' => $repair->technician?->name,

                'images' => $repair->images->whereNull('timeline_id')->map(fn ($image) => [
                    'id' => $image->id,
                    'url' => route('repairs.images.show', ['repair' => $repair->id, 'image' => $image->id], false),
                ]),

                'timelines' => $repair->timelines->map(fn ($timeline) => [
                    'id' => $timeline->id,
                    'title' => $timeline->title,
                    'description' => $timeline->description,
                    'status' => $timeline->status,
                    'issue' => $timeline->issue,
                    'parts_needed' => $timeline->parts_needed,
                    'waiting_for_parts' => (bool) $timeline->waiting_for_parts,
                    'waiting_mode' => $timeline->waiting_mode ?? ($timeline->waiting_for_parts ? 'parts' : 'repair_now'),
                    'expected_days' => $timeline->expected_days,
                    'images' => $timeline->images->map(fn ($image) => [
                        'id' => $image->id,
                        'url' => route('repairs.images.show', ['repair' => $repair->id, 'image' => $image->id], false),
                    ]),
                    'created_at' => $timeline->created_at?->format('d/m/Y H:i'),
                    'user' => $timeline->user?->name,
                ]),
                'waiting_for_parts' => (bool) ($latestTimeline?->waiting_for_parts ?? false),
                'waiting_mode' => $latestTimeline?->waiting_mode ?? ($latestTimeline?->waiting_for_parts ? 'parts' : 'repair_now'),
                'parts_needed' => $latestTimeline?->parts_needed,
                'expected_days' => $latestTimeline?->expected_days,

                'imei' =>
                    $repair->imei,

                'status' =>
                    $repair->status,

                'created_at' =>
                    $repair->created_at?->format(
                        'd/m/Y H:i'
                    ),
                'received_at' =>
                    ($repair->received_at ?? $repair->created_at)?->format(
                        'd/m/Y H:i'
                    ),
                ];
            })

            ->withQueryString();

        $stats = [
            'total_count' => (int) $statusCounts->sum(),
            'pending_count' => (int) ($statusCounts['pending'] ?? 0),
            'repairing_count' => (int) ($statusCounts['repairing'] ?? 0),
            'done_count' => (int) ($statusCounts['done'] ?? 0),
            'returned_count' => (int) ($statusCounts['returned'] ?? 0),
            'cancelled_count' => (int) ($statusCounts['cancelled'] ?? 0),
        ];
        $filters = [
            'search' => $search,
            'status' => $status,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'sort_by' => $sortBy,
            'sort_order' => $sortOrder,
            'per_page' => $perPage,
        ];

        // Dùng toàn bộ lịch sử hủy để gợi ý nhất quán, không bị giới hạn bởi trang/lọc hiện tại.
        $cancelReasonSuggestions = RepairTimeline::query()
            ->where('status', 'cancelled')
            ->whereNotNull('description')
            ->whereRaw("TRIM(description) <> ''")
            ->selectRaw('TRIM(description) as reason, COUNT(*) as usage_count')
            ->groupByRaw('TRIM(description)')
            ->orderByDesc('usage_count')
            ->orderBy('reason')
            ->limit(20)
            ->get()
            ->map(fn (RepairTimeline $timeline): array => [
                'reason' => $timeline->reason,
                'usage_count' => (int) $timeline->usage_count,
            ])
            ->values();

        if ($request->expectsJson()) {
            return response()->json([
                'repairs' => $repairs,
                'stats' => $stats,
                'filters' => $filters,
                'cancelReasonSuggestions' => $cancelReasonSuggestions,
            ], 200, [
                // Trạng thái phiếu có thể vừa đổi bởi thao tác hủy, không dùng lại phản hồi danh sách cũ.
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]);
        }

        return inertia(

            'Repairs/Index',

            [

                'repairs' => $repairs,
                'createdRepairId' => $createdRepairId,
                'stats' => $stats,
                'filters' => $filters,
                'cancelReasonSuggestions' => $cancelReasonSuggestions,
            ]
        );

        }

    /**
     * Phục vụ ảnh sửa chữa từ public disk, không phụ thuộc storage symlink.
     */
    public function image(Repair $repair, RepairImage $image): \Symfony\Component\HttpFoundation\Response
    {
        abort_unless((int) $image->repair_id === (int) $repair->id, 404);

        $disk = Storage::disk('public');
        abort_unless($disk->exists($image->image_path), 404);

        return $disk->response($image->image_path, null, [
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function destroyImage(Repair $repair, RepairImage $image): JsonResponse
    {
        abort_unless((int) $image->repair_id === (int) $repair->id, 404);

        $disk = Storage::disk('public');
        if ($disk->exists($image->image_path) && ! $disk->delete($image->image_path)) {
            return response()->json(['message' => 'Không thể xóa tệp ảnh.'], 500);
        }

        $image->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Gợi ý dữ liệu.
     */
    public function suggestions(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->query('keyword', ''));
        $issues = collect();
        $accessories = collect();
        if ($keyword === '') {
            // Chỉ lấy các phiếu gần đây để không quét cả bảng mỗi lần mở form.
            $issues = Repair::query()
                ->whereNotNull('issue')
                ->latest('id')
                ->limit(1000)
                ->pluck('issue')
                ->flatten()
                ->filter()
                // Lỗi gặp nhiều nhất đứng trước.
                ->countBy()
                ->sortDesc()
                ->keys()
                ->map(fn ($issue) => (string) $issue)
                ->values();

            $accessories = Repair::query()
                ->whereNotNull('accessories')
                ->latest('id')
                ->limit(1000)
                ->pluck('accessories')
                ->flatten()
                ->filter()
                ->unique()
                ->values();
        }
        $devices = collect();
        $imeis = collect();
        $customers = collect();

        if (mb_strlen($keyword) >= 2) {
            $like = '%' . $keyword . '%';

            $customers = Customer::query()
                ->where(fn ($query) => $query
                    ->where('full_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('cccd', 'like', $like)
                    ->orWhere('code', 'like', $like))
                ->orderBy('full_name')
                ->limit(8)
                ->get(['id', 'code', 'full_name', 'phone', 'cccd', 'debt_balance']);

            $devices = Repair::query()
                ->where(fn ($query) => $query->where('device_name', 'like', $like)->orWhere('model', 'like', $like)->orWhere('imei', 'like', $like))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get(['device_name', 'model', 'imei', 'created_at', 'updated_at'])
                ->map(fn (Repair $repair): array => [
                    'name' => $repair->device_name,
                    'model' => $repair->model,
                    'imei' => $repair->imei,
                    'source' => 'Đã từng sửa',
                    'activity_at' => ($repair->updated_at ?? $repair->created_at)?->toAtomString(),
                ]);

            $customerDevices = CustomerDevice::query()
                ->where(fn ($query) => $query->where('model', 'like', $like)->orWhere('brand', 'like', $like)->orWhere('imei', 'like', $like)->orWhere('serial', 'like', $like))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get(['brand', 'model', 'imei', 'serial', 'created_at', 'updated_at'])
                ->map(fn (CustomerDevice $device): array => [
                    'name' => trim(implode(' ', array_filter([$device->brand, $device->model]))) ?: 'Thiết bị khách hàng',
                    'imei' => $device->imei ?: $device->serial,
                    'source' => 'Thiết bị khách hàng',
                    'activity_at' => ($device->updated_at ?? $device->created_at)?->toAtomString(),
                ]);

            $soldProducts = Product::query()
                ->where(fn ($query) => $query
                    ->where(fn ($byName) => $byName
                        ->where('name', 'like', $like)
                        ->where(fn ($sold) => $sold->whereHas('imeis')->orWhereExists(
                            fn ($sales) => $sales->selectRaw('1')->from('sale_items')->whereColumn('sale_items.product_id', 'products.id')
                        )))
                    // Gõ Model: lấy luôn tên sản phẩm có Model đó (không cần đã từng bán)
                    ->orWhere('model', 'like', $like))
                ->orderByDesc('updated_at')
                ->orderBy('name')
                ->limit(10)
                ->get(['name', 'model', 'created_at', 'updated_at'])
                ->map(fn (Product $product): array => [
                    'name' => $product->name,
                    'model' => $product->model,
                    'imei' => null,
                    'activity_at' => ($product->updated_at ?? $product->created_at)?->toAtomString(),
                    'source' => filled($product->model) && mb_stripos((string) $product->model, $keyword) !== false ? 'Sản phẩm · Model' : 'Đã mua bán',
                ]);

            $activityTimestamp = fn (array $item): int => strtotime((string) ($item['activity_at'] ?? '')) ?: 0;

            $devices = $devices->concat($customerDevices)->concat($soldProducts)
                ->filter(fn (array $item) => filled($item['name']))
                // Thiết bị có tác động mới nhất lên đầu (trước khi loại trùng để giữ bản mới nhất).
                ->sortByDesc($activityTimestamp)
                ->unique(fn (array $item) => mb_strtolower($item['name']))
                ->take(10)
                ->values();

            $repairImeis = Repair::query()
                ->with('customer:id,full_name,phone,cccd,debt_balance')
                ->where(fn ($query) => $query->where('device_name', 'like', $like)->orWhere('model', 'like', $like)->orWhere('imei', 'like', $like)->orWhere('serial', 'like', $like))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get([
                    'id', 'customer_id', 'device_name', 'model', 'imei', 'serial', 'issue', 'repair_request', 'accessories',
                    'estimated_cost', 'note', 'created_at', 'updated_at', 'repair_warranty_expires_at',
                    'repair_warranty_voided_at', 'repair_warranty_void_reason',
                ])
                ->map(fn (Repair $repair): array => [
                    'repair_id' => $repair->id,
                    'imei' => $repair->imei ?: $repair->serial,
                    'name' => $repair->device_name,
                    'model' => $repair->model,
                    'source' => 'Đã sửa · ' . $repair->created_at?->format('d/m/Y'),
                    'source_date' => $repair->created_at?->toAtomString(),
                    'activity_at' => ($repair->updated_at ?? $repair->created_at)?->toAtomString(),
                    'customer' => $repair->customer ? [
                        'id' => $repair->customer->id,
                        'full_name' => $repair->customer->full_name,
                        'phone' => $repair->customer->phone,
                        'cccd' => $repair->customer->cccd,
                        'debt_balance' => (float) $repair->customer->debt_balance,
                    ] : null,
                    'device_data' => [
                        'issue' => $repair->issue ?? [],
                        'repair_request' => $repair->repair_request,
                        'accessories' => $repair->accessories ?? [],
                        'estimated_cost' => $repair->estimated_cost,
                        'note' => $repair->note,
                    ],
                    'warranty' => $repair->repair_warranty_expires_at ? [
                        'source_type' => 'repair',
                        'source_id' => $repair->id,
                        'source_customer_id' => $repair->customer_id,
                        'expires_at' => $repair->repair_warranty_expires_at->toAtomString(),
                        'voided_at' => $repair->repair_warranty_voided_at?->toAtomString(),
                        'void_reason' => $repair->repair_warranty_void_reason,
                        'active' => ! $repair->repair_warranty_voided_at && $repair->repair_warranty_expires_at->endOfDay()->gte(now()),
                    ] : null,
                ]);

            $customerImeis = CustomerDevice::query()
                ->with('customer:id,full_name,phone,cccd,debt_balance')
                ->where(fn ($query) => $query->where('brand', 'like', $like)->orWhere('model', 'like', $like)->orWhere('imei', 'like', $like)->orWhere('serial', 'like', $like))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'customer_id', 'model', 'brand', 'imei', 'serial', 'created_at', 'updated_at'])
                ->map(fn (CustomerDevice $device): array => [
                    'imei' => $device->imei ?: $device->serial,
                    'name' => trim(implode(' ', array_filter([$device->brand, $device->model]))) ?: null,
                    'source' => 'Thiết bị khách hàng',
                    'source_date' => $device->created_at?->toAtomString(),
                    'activity_at' => ($device->updated_at ?? $device->created_at)?->toAtomString(),
                    'customer' => $device->customer ? [
                        'id' => $device->customer->id,
                        'full_name' => $device->customer->full_name,
                        'phone' => $device->customer->phone,
                        'cccd' => $device->customer->cccd,
                        'debt_balance' => (float) $device->customer->debt_balance,
                    ] : null,
                ]);

            $productImeis = ProductImei::query()
                ->with([
                    'product:id,name,model,warranty_days',
                    // Nạp sẵn lịch sử bán của cả 10 IMEI trong 1 truy vấn thay vì mỗi IMEI một truy vấn.
                    'saleItems' => fn ($saleItems) => $saleItems
                        ->with('sale:id,code,customer_id,created_at,status', 'sale.customer:id,full_name,phone,cccd,debt_balance')
                        ->whereHas('sale', fn ($query) => $query->where('status', '!=', 'cancelled'))
                        ->latest('id'),
                ])
                ->where(fn ($query) => $query->where('imei', 'like', $like)->orWhere('serial', 'like', $like)->orWhereHas('product', fn ($productQuery) => $productQuery->where(fn ($match) => $match->where('name', 'like', $like)->orWhere('model', 'like', $like))))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get([
                    'id', 'imei', 'serial', 'product_id', 'status', 'is_used', 'sold_at', 'updated_at', 'customer_warranty_days',
                    'customer_warranty_expires_at', 'customer_warranty_voided_at', 'customer_warranty_void_reason',
                ])
                ->map(function (ProductImei $item): array {
                    $saleItems = $item->saleItems;
                    $saleItem = $saleItems->first();
                    $soldAt = $item->sold_at
                        ? Carbon::parse($item->sold_at)
                        : ($saleItem?->sale?->created_at ? Carbon::parse($saleItem->sale->created_at) : null);
                    $days = $item->customer_warranty_days;
                    $expiresAt = $days !== null
                        ? ($item->customer_warranty_expires_at
                            ? Carbon::parse($item->customer_warranty_expires_at)
                            : ((int) $days > 0 && $soldAt ? $soldAt->copy()->addDays((int) $days) : null))
                        : ($item->customer_warranty_expires_at
                            ? Carbon::parse($item->customer_warranty_expires_at)
                            : ((int) ($item->product?->warranty_days ?? 0) > 0 && $soldAt
                                ? $soldAt->copy()->addDays((int) $item->product->warranty_days)
                                : null));
                    $purchasers = $saleItems
                        ->filter(fn ($row) => $row->sale?->customer)
                        ->map(function ($row) use ($saleItem, $item, $expiresAt): array {
                            $purchasedAt = $row->sale?->created_at ? Carbon::parse($row->sale->created_at) : null;
                            $isLatestSale = $saleItem && (int) $row->id === (int) $saleItem->id;
                            $purchaserWarrantyDays = $isLatestSale
                                ? (int) ($item->customer_warranty_days ?? $item->product?->warranty_days ?? 0)
                                : (int) ($item->product?->warranty_days ?? 0);
                            $purchaserExpiresAt = $isLatestSale
                                ? $expiresAt
                                : ($purchaserWarrantyDays > 0 && $purchasedAt
                                    ? $purchasedAt->copy()->addDays($purchaserWarrantyDays)
                                    : null);
                            $purchaserWarrantyVoidedAt = $isLatestSale
                                ? $item->customer_warranty_voided_at
                                : null;

                            return [
                                'id' => $row->sale->customer->id,
                                'full_name' => $row->sale->customer->full_name,
                                'phone' => $row->sale->customer->phone,
                                'cccd' => $row->sale->customer->cccd,
                                'debt_balance' => (float) $row->sale->customer->debt_balance,
                                'invoice_code' => $row->sale->code,
                                'purchased_at' => $purchasedAt?->toAtomString(),
                                'warranty_expires_at' => $purchaserExpiresAt?->toAtomString(),
                                'warranty_active' => $purchaserExpiresAt
                                    && ! $purchaserWarrantyVoidedAt
                                    && $purchaserExpiresAt->endOfDay()->gte(now()),
                                'warranty_voided_at' => $purchaserWarrantyVoidedAt?->toAtomString(),
                                'sale_item_id' => $row->id,
                            ];
                        })
                        ->unique(fn (array $purchaser) => $purchaser['sale_item_id'])
                        ->values();

                    return [
                        'imei' => $item->imei ?: $item->serial,
                        'is_used' => (bool) $item->is_used,
                        'name' => $item->product?->name,
                        'model' => $item->product?->model,
                        'source' => $item->status === ProductImei::STATUS_IN_STOCK ? 'Còn trong kho' : 'Đã mua bán',
                        'inventory_status' => $item->status,
                        'in_stock' => $item->status === ProductImei::STATUS_IN_STOCK,
                        'source_date' => $soldAt?->toAtomString(),
                        'activity_at' => collect([$item->updated_at, $soldAt])
                            ->filter()
                            ->map(fn ($time) => Carbon::parse($time))
                            ->sortDesc()
                            ->first()?->toAtomString(),
                        'purchase_info' => $saleItem?->sale
                            ? 'Hóa đơn ' . $saleItem->sale->code . ' · ' . Carbon::parse($saleItem->sale->created_at)->format('d/m/Y')
                            : null,
                        'customer' => $saleItem?->sale?->customer ? [
                            'id' => $saleItem->sale->customer->id,
                            'full_name' => $saleItem->sale->customer->full_name,
                            'phone' => $saleItem->sale->customer->phone,
                            'cccd' => $saleItem->sale->customer->cccd,
                            'debt_balance' => (float) $saleItem->sale->customer->debt_balance,
                        ] : null,
                        'purchasers' => $purchasers,
                        'warranty' => ($expiresAt || $item->customer_warranty_voided_at) ? [
                            'source_type' => $saleItem ? 'sale_item' : null,
                            'source_id' => $saleItem?->id,
                            'sale_id' => $saleItem?->sale?->id,
                            'sale_customer_id' => $saleItem?->sale?->customer_id,
                            'invoice_code' => $saleItem?->sale?->code,
                            'expires_at' => $expiresAt?->toAtomString(),
                            'voided_at' => $item->customer_warranty_voided_at?->toAtomString(),
                            'void_reason' => $item->customer_warranty_void_reason,
                            'active' => ! $item->customer_warranty_voided_at && $expiresAt?->endOfDay()->gte(now()),
                        ] : null,
                    ];
                });

            $imeis = $repairImeis->concat($customerImeis)->concat($productImeis)
                ->filter(fn (array $item) => filled($item['imei']))
                ->groupBy(fn (array $item) => mb_strtolower(trim((string) $item['imei'])))
                ->map(function ($matches): array {
                    $withWarranty = $matches
                        ->filter(fn (array $item) => filled($item['warranty'] ?? null))
                        ->sortByDesc(fn (array $item) => ($item['warranty']['active'] ?? false)
                            ? 3
                            : (filled($item['warranty']['voided_at'] ?? null) ? 2 : 1))
                        ->first();
                    $item = $withWarranty ?: $matches->first();
                    if ($withWarranty) {
                        $item['warranty'] = $withWarranty['warranty'];
                    }
                    $withCustomer = $matches->first(fn (array $match) => ! empty($match['customer']));
                    $withDeviceData = $matches->first(fn (array $match) => ! empty($match['device_data']));
                    $withDate = $matches->first(fn (array $match) => ! empty($match['source_date']));
                    $withPurchase = $matches->first(fn (array $match) => ! empty($match['purchase_info']));
                    $inventoryMatch = $matches->first(fn (array $match) => array_key_exists('inventory_status', $match));
                    $purchasers = $matches
                        ->flatMap(fn (array $match) => $match['purchasers'] ?? [])
                        ->unique(fn (array $purchaser) => $purchaser['sale_item_id'] ?? $purchaser['id'])
                        ->values();
                    if (! empty($withWarranty['customer'] ?? null)) {
                        $item['customer'] = $withWarranty['customer'];
                    } elseif ($withCustomer) {
                        $item['customer'] = $withCustomer['customer'];
                    }
                    if ($withDeviceData) $item['device_data'] = $withDeviceData['device_data'];
                    if (empty($item['source_date']) && $withDate) $item['source_date'] = $withDate['source_date'];
                    if ($withPurchase) $item['purchase_info'] = $withPurchase['purchase_info'];
                    if ($inventoryMatch) {
                        $item['inventory_status'] = $inventoryMatch['inventory_status'];
                        $item['in_stock'] = (bool) ($inventoryMatch['in_stock'] ?? false);
                        if ($item['in_stock']) $item['source'] = 'Còn trong kho';
                    }
                    $item['purchasers'] = $purchasers;
                    $item['is_used'] = $matches->contains(fn ($match) => ! empty($match['is_used']));
                    $item['activity_at'] = $matches
                        ->pluck('activity_at')
                        ->filter()
                        ->sortByDesc(fn ($time) => strtotime((string) $time) ?: 0)
                        ->first();
                    $uniquePurchaserCustomers = $purchasers->unique('id')->values();
                    if ($uniquePurchaserCustomers->count() === 1) {
                        $item['customer'] = $uniquePurchaserCustomers->first();
                    } elseif ($uniquePurchaserCustomers->count() > 1) {
                        // Do not auto-select an arbitrary buyer when an IMEI has multiple purchase owners.
                        $item['customer'] = null;
                    }
                    return $item;
                })
                // Thiết bị có tác động mới nhất lên đầu.
                ->sortByDesc($activityTimestamp)
                ->take(10)
                ->values();

            $excludedRepairId = (int) $request->query('exclude_repair_id', 0);
            $activeRepairsByImei = Repair::query()
                ->whereIn('status', ['pending', 'repairing'])
                ->where(fn ($query) => $query
                    ->where('device_name', 'like', $like)
                    ->orWhere('imei', 'like', $like)
                    ->orWhere('serial', 'like', $like))
                ->when($excludedRepairId > 0, fn ($query) => $query->where('id', '!=', $excludedRepairId))
                ->get(['id', 'code', 'status', 'imei', 'serial'])
                ->flatMap(function (Repair $repair): array {
                    $activeRepair = [
                        'id' => $repair->id,
                        'code' => $repair->code,
                        'status' => $repair->status,
                    ];
                    return collect([$repair->imei, $repair->serial])
                        ->filter(fn ($identifier) => filled($identifier))
                        ->mapWithKeys(fn ($identifier) => [mb_strtolower(trim((string) $identifier)) => $activeRepair])
                        ->all();
                })
                ->all();
            $activeRepairsByImei = collect($activeRepairsByImei);

            $attachActiveRepair = function (array $item) use ($activeRepairsByImei): array {
                $identifier = mb_strtolower(trim((string) ($item['imei'] ?? '')));
                if ($identifier !== '' && $activeRepairsByImei->has($identifier)) {
                    $item['active_repair'] = $activeRepairsByImei->get($identifier);
                }
                return $item;
            };
            $devices = $devices->map($attachActiveRepair);
            $imeis = $imeis->map($attachActiveRepair);
        }

        return response()->json([
            'issues' => $issues,
            'accessories' => $accessories,
            'devices' => $devices,
            'imeis' => $imeis,
            'customers' => $customers,
        ]);
    }

    /** Lịch sử thiết bị khách đã sửa chữa hoặc mua hàng. */
    public function customerDevices(Customer $customer): JsonResponse
    {
        $repairs = Repair::query()
            ->where('customer_id', $customer->id)
            ->latest('id')
            ->limit(30)
            ->get([
                'id', 'device_name', 'model', 'imei', 'serial', 'issue', 'repair_request',
                'accessories', 'estimated_cost', 'note', 'repair_warranty_started_at',
                'repair_warranty_expires_at', 'repair_warranty_voided_at', 'repair_warranty_void_reason',
            ])
            ->map(fn (Repair $repair): array => [
                'key' => 'repair-' . $repair->id,
                'repair_id' => $repair->id,
                'device_name' => $repair->device_name,
                'model' => $repair->model,
                'imei' => $repair->imei,
                'serial' => $repair->serial,
                'issue' => $repair->issue ?? [],
                'repair_request' => $repair->repair_request,
                'accessories' => $repair->accessories ?? [],
                'estimated_cost' => $repair->estimated_cost,
                'note' => $repair->note,
                'source' => 'Đã sửa · ' . $repair->created_at?->format('d/m/Y'),
                'source_date' => $repair->created_at?->toAtomString(),
                'warranty' => $repair->repair_warranty_expires_at ? [
                    'source_type' => 'repair',
                    'source_id' => $repair->id,
                    'started_at' => $repair->repair_warranty_started_at?->toAtomString(),
                    'expires_at' => $repair->repair_warranty_expires_at->toAtomString(),
                    'voided_at' => $repair->repair_warranty_voided_at?->toAtomString(),
                    'void_reason' => $repair->repair_warranty_void_reason,
                    'active' => ! $repair->repair_warranty_voided_at && $repair->repair_warranty_expires_at->endOfDay()->gte(now()),
                ] : null,
            ]);

        $savedDevices = CustomerDevice::query()
            ->where('customer_id', $customer->id)
            ->latest('id')
            ->limit(30)
            ->get(['id', 'brand', 'model', 'imei', 'serial'])
            ->map(fn (CustomerDevice $device): array => [
                'key' => 'customer-device-' . $device->id,
                'device_name' => trim(implode(' ', array_filter([$device->brand, $device->model]))) ?: 'Thiết bị khách hàng',
                'imei' => $device->imei,
                'serial' => $device->serial,
                'screen_password' => null,
                'screen_pattern' => null,
                'account_type' => null,
                'account_email' => null,
                'account_password' => null,
                'issue' => [],
                'repair_request' => null,
                'accessories' => [],
                'estimated_cost' => null,
                'note' => null,
                'source' => 'Thiết bị đã lưu',
                'warranty' => null,
            ]);

        $latestImeiSales = DB::table('sale_items as latest_imei_items')
            ->join('sales as latest_imei_sales', 'latest_imei_sales.id', '=', 'latest_imei_items.sale_id')
            ->where('latest_imei_sales.status', '!=', 'cancelled')
            ->whereNotNull('latest_imei_items.product_imei_id')
            // Chỉ xét các IMEI khách này từng mua, tránh gom nhóm toàn bộ bảng sale_items.
            ->whereIn('latest_imei_items.product_imei_id', fn ($query) => $query
                ->select('customer_items.product_imei_id')
                ->from('sale_items as customer_items')
                ->join('sales as customer_sales', 'customer_sales.id', '=', 'customer_items.sale_id')
                ->where('customer_sales.customer_id', $customer->id)
                ->whereNotNull('customer_items.product_imei_id'))
            ->groupBy('latest_imei_items.product_imei_id')
            ->selectRaw('latest_imei_items.product_imei_id, MAX(latest_imei_items.id) as latest_sale_item_id');

        $purchases = DB::table('sales')
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->leftJoin('product_imeis', 'product_imeis.id', '=', 'sale_items.product_imei_id')
            ->leftJoinSub($latestImeiSales, 'latest_imei_sale', fn ($join) => $join->on('latest_imei_sale.product_imei_id', '=', 'sale_items.product_imei_id'))
            ->where('sales.customer_id', $customer->id)
            ->where('sales.status', '!=', 'cancelled')
            ->orderByDesc('sales.created_at')
            ->limit(30)
            ->get([
                'sale_items.id', 'sale_items.product_imei_id', 'sales.id as sale_id', 'sales.code as invoice_code',
                'sales.created_at as purchased_at', 'products.name as device_name', 'products.model as model', 'products.warranty_days',
                'latest_imei_sale.latest_sale_item_id',
                'product_imeis.imei', 'product_imeis.serial', 'product_imeis.customer_warranty_expires_at',
                'product_imeis.customer_warranty_days',
                'product_imeis.customer_warranty_voided_at', 'product_imeis.customer_warranty_void_reason',
            ])
            ->map(function (object $item): array {
                $isLatestSale = $item->product_imei_id && (int) $item->id === (int) $item->latest_sale_item_id;
                $expiresAt = $isLatestSale && $item->customer_warranty_days !== null
                    ? ($item->customer_warranty_expires_at
                        ? Carbon::parse($item->customer_warranty_expires_at)
                        : ((int) $item->customer_warranty_days > 0
                            ? Carbon::parse($item->purchased_at)->addDays((int) $item->customer_warranty_days)
                            : null))
                    : ($isLatestSale && $item->customer_warranty_expires_at
                        ? Carbon::parse($item->customer_warranty_expires_at)
                        : ((int) $item->warranty_days > 0
                            ? Carbon::parse($item->purchased_at)->addDays((int) $item->warranty_days)
                            : null));
                $warrantyVoidedAt = $isLatestSale && $item->customer_warranty_voided_at
                    ? Carbon::parse($item->customer_warranty_voided_at)
                    : null;

                return [
                'key' => 'purchase-' . $item->id,
                'device_name' => $item->device_name,
                'model' => $item->model,
                'imei' => $item->imei,
                'serial' => $item->serial,
                'screen_password' => null,
                'screen_pattern' => null,
                'account_type' => null,
                'account_email' => null,
                'account_password' => null,
                'issue' => [],
                'repair_request' => null,
                'accessories' => [],
                'estimated_cost' => null,
                'note' => null,
                'source' => 'Đã mua · ' . Carbon::parse($item->purchased_at)->format('d/m/Y'),
                'source_date' => Carbon::parse($item->purchased_at)->toAtomString(),
                'warranty' => $item->product_imei_id && $expiresAt ? [
                    'source_type' => 'sale_item',
                    'source_id' => $item->id,
                    'sale_id' => $item->sale_id,
                    'invoice_code' => $item->invoice_code,
                    'started_at' => Carbon::parse($item->purchased_at)->toAtomString(),
                    'expires_at' => $expiresAt->toAtomString(),
                    'voided_at' => $warrantyVoidedAt?->toAtomString(),
                    'void_reason' => $isLatestSale ? $item->customer_warranty_void_reason : null,
                    'active' => ! $warrantyVoidedAt && $expiresAt->endOfDay()->gte(now()),
                ] : null,
                ];
            });

        $devices = $repairs->concat($savedDevices)->concat($purchases)
            ->filter(fn (array $device) => filled($device['device_name']))
            ->values();

        return response()->json(['devices' => $devices]);
    }

    /** Find an exact phone match before customer details are saved. */
    public function customerByPhone(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);

        $customer = $this->findCustomerByPhone(trim($validated['phone']));

        return response()->json([
            'customer' => $customer,
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    private function findCustomerByPhone(string $phone): ?Customer
    {
        $normalizedPhone = preg_replace('/\\D+/', '', $phone) ?? '';
        $query = Customer::query()->where('phone', $phone);
        if (strlen($normalizedPhone) >= 7) {
            $normalizedColumn = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), '.', ''), '/', '')";
            $query->orWhereRaw("{$normalizedColumn} = ?", [$normalizedPhone]);
        }

        return $query->first();
    }

    /**
     * Tìm hoặc tạo khách theo thông tin tiếp nhận. Dùng chung cho tạo và sửa phiếu.
     * `$currentCustomerId` là khách đang gắn với phiếu (khi sửa) để không chặn lại khách cũ.
     */
    private function resolveIntakeCustomer(array $input, ?int $currentCustomerId = null): ?Customer
    {
        $customerName = trim((string) ($input['customer_name'] ?? ''));
        if (mb_strtolower($customerName) === 'khách lẻ') {
            $customerName = '';
        }

        $customer = !empty($input['customer_id'])
            ? Customer::query()->findOrFail($input['customer_id'])
            : (!empty($input['customer_phone'])
                ? Customer::query()->where('phone', $input['customer_phone'])->first()
                : null);
        if ($customer && ($currentCustomerId === null || (int) $customer->id !== $currentCustomerId)) {
            $customer->assertCanTransact();
        }

        $hasCustomerDetails = $customerName !== ''
            || filled($input['customer_phone'] ?? null)
            || filled($input['identity_card'] ?? null);
        if (!$customer && $hasCustomerDetails && $customerName === '') {
            throw ValidationException::withMessages(['customer_name' => 'Nhập tên khách hàng hoặc để trống toàn bộ thông tin để tiếp nhận khách lẻ.']);
        }

        if (!$customer && $hasCustomerDetails) {
            return app(\App\Services\CustomerService::class)->create([
                'full_name' => $customerName,
                'phone' => $input['customer_phone'] ?? null,
                'cccd' => $input['identity_card'] ?? null,
            ]);
        }

        if ($customer) {
            // Giữ thông tin khách trong hồ sơ đồng bộ với thông tin nhập lúc tiếp nhận.
            $customer->update([
                'full_name' => $customerName ?: $customer->full_name,
                'phone' => $input['customer_phone'] ?? null,
                'cccd' => $input['identity_card'] ?? null,
            ]);
        }

        return $customer;
    }

    /** Mã phiếu SC-14 chữ số; nếu giây này đã có phiếu (kể cả đã xóa) thì dời sang giây kế tiếp. */
    private function generateCode(): string
    {
        $moment = now();
        while (Repair::withTrashed()->where('code', 'SC-' . $moment->format('YmdHis'))->exists()) {
            $moment = $moment->copy()->addSecond();
        }

        return 'SC-' . $moment->format('YmdHis');
    }

    /** Require an explicit choice before a matching phone can overwrite a different customer. */
    private function applyCustomerPhoneConflictChoice(array &$data): void
    {
        $phone = trim((string) ($data['customer_phone'] ?? ''));
        if ($phone === '') return;

        $existing = $this->findCustomerByPhone($phone);
        if (!$existing) return;

        $normalizeName = static fn ($value): string => mb_strtolower(preg_replace('/\\s+/u', ' ', trim((string) $value)) ?? '');
        $normalizeId = static fn ($value): string => preg_replace('/[^[:alnum:]]/u', '', mb_strtolower(trim((string) $value))) ?? '';
        $detailsDiffer = $normalizeName($existing->full_name) !== $normalizeName($data['customer_name'] ?? '')
            || $normalizeId($existing->cccd) !== $normalizeId($data['identity_card'] ?? '');

        if (!$detailsDiffer) {
            $data['customer_id'] = $existing->id;
            return;
        }

        $action = $data['customer_conflict_action'] ?? null;
        if ($action === 'replace') {
            $data['customer_id'] = $existing->id;
            return;
        }

        if ($action === 'contact') {
            $data['customer_id'] = null;
            $data['customer_phone'] = null;
            $data['contact_phone'] = $phone;
            return;
        }

        throw ValidationException::withMessages([
            'customer_phone' => 'Số điện thoại đã thuộc hồ sơ khách khác. Hãy xác nhận thay thông tin hoặc chuyển số sang SĐT liên hệ khác.',
        ]);
    }

    /** Return sensitive device credentials only for an explicitly opened repair. */
    public function credentials(Repair $repair): JsonResponse
    {
        return response()->json([
            'screen_password' => $repair->screen_password,
            'screen_pattern' => $repair->screen_pattern,
            'screen_lock_type' => $repair->screen_lock_type,
            'account_type' => $repair->account_type,
            'account_email' => $repair->account_email,
            'account_password' => $repair->account_password,
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * Gợi ý mật khẩu/tài khoản máy khách đã để lại lúc mua hàng (theo IMEI hoặc serial).
     */
    public function saleCredentials(Request $request): JsonResponse
    {
        $code = trim((string) $request->query('code', ''));
        $headers = ['Cache-Control' => 'no-store, private'];
        if (mb_strlen($code) < 5) {
            return response()->json(['found' => false], 200, $headers);
        }

        $imeiIds = ProductImei::query()
            ->where(fn ($q) => $q->where('imei', $code)->orWhere('serial', $code))
            ->pluck('id');
        if ($imeiIds->isEmpty()) {
            return response()->json(['found' => false], 200, $headers);
        }

        $item = \App\Models\SaleItem::query()
            ->whereIn('product_imei_id', $imeiIds)
            ->where(fn ($q) => $q->whereNotNull('device_screen_password')
                ->orWhereNotNull('device_screen_pattern')
                ->orWhereNotNull('device_account_email')
                ->orWhereNotNull('device_account_password'))
            ->whereHas('sale', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->with('sale')
            ->latest('id')
            ->first();
        if (! $item) {
            return response()->json(['found' => false], 200, $headers);
        }

        return response()->json([
            'found' => true,
            'sale_code' => $item->sale?->code,
            'sold_at' => optional($item->sale?->created_at)->toAtomString(),
        ] + \App\Support\DeviceCredentialAccess::payload($item), 200, $headers);
    }

    /**
     * Lưu phiếu sửa.
     */
    public function store(
        RepairRequest $request
    ): RedirectResponse|JsonResponse {

        $customerInput = $request->only([
            'customer_id', 'customer_conflict_action', 'customer_name', 'customer_phone', 'contact_phone', 'identity_card',
        ]);
        $this->applyCustomerPhoneConflictChoice($customerInput);

        DB::beginTransaction();

        try {

            $this->ensureImeiHasNoOpenRepair($request->input('imei'));

            /*
            |--------------------------------------------------------------------------
            | Customer
            |--------------------------------------------------------------------------
            */

            $customer = $this->resolveIntakeCustomer($customerInput);

            $hasWarrantySource = $request->filled('warranty_source_type') && $request->filled('warranty_source_id');
            if ($hasWarrantySource && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'Cần chọn khách hàng để xác nhận bảo hành.']);
            }
            $warranty = $hasWarrantySource
                ? $this->resolveWarrantySource(
                    $customer,
                    (string) $request->input('warranty_source_type'),
                    (int) $request->input('warranty_source_id'),
                    (string) $request->input('imei', ''),
                )
                : null;

            /*
            |--------------------------------------------------------------------------
            | Repair
            |--------------------------------------------------------------------------
            */

            $repair = Repair::query()

                ->create([

                    'code' => $this->generateCode(),

                    'customer_id' => $customer?->id,

                    'contact_phone' =>
                        $customerInput['contact_phone'] ?? null,

                    'device_name' =>
                        $request->device_name,

                    'model' =>
                        $request->input('model'),

                    'imei' =>
                        $request->imei,

                    'screen_password' =>
                        $request->screen_password,

                    'screen_pattern' =>
                        $request->screen_pattern,

                    'screen_lock_type' => $request->screen_lock_type,

                    'account_type' =>
                        $request->account_type,

                    'account_email' =>
                        $request->account_email,

                    'account_password' =>
                        $request->account_password,

                    'issue' =>
                        $request->issue,

                    'repair_request' =>
                        $request->repair_request,

                    'accessories' =>
                        $request->accessories,

                    'estimated_cost' =>
                        $request->estimated_cost,

                    'note' =>
                        $request->note,

                    'status' =>
                        'pending',

                    'intake_type' => 'repair',
                    'warranty_source_type' => $warranty['source_type'] ?? null,
                    'warranty_source_id' => $warranty['source_id'] ?? null,
                    'warranty_expires_at' => $warranty['expires_at'] ?? null,
                    'warranty_status' => $warranty ? 'eligible' : null,

                    'received_at' =>
                        now(),
                ]);

            if ($customer) {
                $deviceLookup = ['customer_id' => $customer->id];
                if ($request->filled('imei')) {
                    $deviceLookup['imei'] = $request->imei;
                } else {
                    $deviceLookup['model'] = $request->device_name;
                }
                CustomerDevice::query()->updateOrCreate($deviceLookup, [
                    'model' => $request->device_name,
                    'serial' => $request->imei,
                ]);
            }





            /*
            |--------------------------------------------------------------------------
            | Tạo timeline
            |--------------------------------------------------------------------------
            */

            RepairTimeline::create([

                'repair_id' =>
                    $repair->id,

                'user_id' =>
                    auth()->id(),

                'status' => 'pending',

                'title' => 'Đã tiếp nhận máy',

                'description' => 'Tạo phiếu sửa chữa mới'
                    . ($warranty ? ' · Có căn cứ bảo hành theo ' . $warranty['reference'] . ', hạn đến ' . Carbon::parse($warranty['expires_at'])->format('d/m/Y') : ''),
            ]);




            /*
            |--------------------------------------------------------------------------
            | Upload ảnh
            |--------------------------------------------------------------------------
            */

            if ($request->hasFile('images')) {

                foreach (
                    $request->file('images')
                    as $image
                ) {

                    $path = $image->store(
                        'repairs',
                        'public'
                    );

                    RepairImage::query()
                        ->create([

                            'repair_id' =>
                                $repair->id,

                            'image_path' =>
                                $path,
                        ]);
                }
            }

            // Phiếu sửa mở từ hồ sơ bảo hành (trang Bảo hành & đổi trả): gắn hai bên với nhau.
            if ($tradeId = (int) $request->input('trade_adjustment_id')) {
                \App\Models\TradeAdjustment::query()
                    ->whereKey($tradeId)->where('kind', 'customer_warranty')->whereNull('repair_id')
                    ->whereIn('stage', ['received', 'processing'])
                    ->update(['repair_id' => $repair->id, 'resolution' => 'repair', 'stage' => 'processing']);
            }

            DB::commit();

            $this->notifyRepairEvent(
                $repair,
                'Tiếp nhận máy sửa chữa mới',
                ($customer?->full_name ?: $customer?->phone ?: $repair->contact_phone ?: 'Khách lẻ') . ' vừa gửi tiếp nhận ' . $repair->device_name . ' (' . $repair->code . ').',
                'repair'
            );

            return redirect()
                ->route('repairs.index', ['created_repair_id' => $repair->id])
                ->with('createdRepairId', $repair->id);

        } catch (\Throwable $e) {

            DB::rollBack();

            throw $e;
        }
    }

    /**
     * Xóa phiếu sửa chữa — chỉ tài khoản Super Admin.
     * Xóa mềm; đồng thời hoàn kho linh kiện và đảo công nợ do phiếu tạo ra.
     */
    public function destroy(Request $request, Repair $repair): RedirectResponse
    {
        abort_unless(
            $request->user()?->hasRole('Super Admin'),
            403,
            'Chỉ tài khoản Super Admin mới được xóa phiếu sửa chữa.'
        );

        DB::transaction(function () use ($repair): void {
            $repair = Repair::query()->lockForUpdate()->findOrFail($repair->id);

            $dependent = Repair::query()
                ->where('warranty_source_type', 'repair')
                ->where('warranty_source_id', $repair->id)
                ->where('id', '!=', $repair->id)
                ->first(['code']);
            if ($dependent) {
                throw ValidationException::withMessages([
                    'repair' => "Phiếu {$repair->code} là căn cứ bảo hành của phiếu {$dependent->code} nên không thể xóa. Hãy xóa phiếu bảo hành đó trước.",
                ]);
            }

            // Hoàn kho linh kiện đã xuất khi hoàn tất sửa.
            foreach ($repair->parts()->get() as $part) {
                if ($this->releaseImeiPart($part)) {
                    continue;
                }
                // Linh kiện xuất theo lô FIFO thì hoàn lại đúng các lô đã lấy; linh kiện xuất
                // trước khi có phân bổ lô chỉ cần cộng lại cột tồn kho bên dưới.
                app(StockBatchAllocator::class)->restore($part);

                if ($part->variant_id) {
                    ProductVariant::query()->lockForUpdate()->find($part->variant_id)?->increment('stock', (int) $part->quantity);
                }
                if ($part->product_id) {
                    Product::withTrashed()->lockForUpdate()->find($part->product_id)?->increment('stock', (int) $part->quantity);
                }
            }

            // Đảo công nợ phát sinh từ phiếu (nợ thiếu khi trả máy, trích tiền thừa trả nợ cũ).
            $debtRows = CustomerDebt::query()
                ->where('source_type', Repair::class)
                ->where('source_id', $repair->id)
                ->get();
            if ($debtRows->isNotEmpty() && $repair->customer_id) {
                $net = (float) $debtRows->where('type', 'increase')->sum('amount')
                    - (float) $debtRows->where('type', 'decrease')->sum('amount');
                $customer = Customer::withTrashed()->lockForUpdate()->find($repair->customer_id);
                if ($customer && abs($net) > 0) {
                    $customer->forceFill(['debt_balance' => max(0, (float) $customer->debt_balance - $net)])->save();
                }
            }
            CustomerDebt::query()
                ->where('source_type', Repair::class)
                ->where('source_id', $repair->id)
                ->delete();

            RepairTimeline::query()->create([
                'repair_id' => $repair->id,
                'user_id' => auth()->id(),
                'status' => $repair->status,
                'title' => 'Xóa phiếu sửa chữa',
                'description' => 'Super Admin đã xóa phiếu; linh kiện được hoàn kho và công nợ liên quan được đảo.',
            ]);

            $repair->delete();
        });

        return back()->with('success', 'Đã xóa phiếu sửa chữa');
    }

    /**
     * Cập nhật trạng thái sửa chữa.
     */
    public function updateStatus(
        Request $request,
        Repair $repair
    ): RedirectResponse|JsonResponse {

        $request->validate([
            'status' => ['sometimes', 'required', 'in:repairing,cancelled'],
            'description' => ['nullable', 'string', 'max:1000'],
            'issue' => ['nullable', 'array'],
            'issue.*' => ['string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
            'waiting_for_parts' => ['nullable', 'boolean'],
            'waiting_mode' => ['nullable', 'in:repair_now,parts,wait_repair'],
            'parts_needed' => ['required_if:waiting_mode,parts', 'nullable', 'string', 'max:1000'],
            'expected_days' => ['required_if:waiting_mode,parts', 'nullable', 'integer', 'min:0', 'max:365'],
            'images' => ['nullable', 'array'],
            'images.*' => ['image', 'max:5120'],
        ]);

        // A receipt accepted into the workshop advances to repairing by default.
        // The default also keeps older clients from failing when they omit status.
        $status = (string) $request->input('status', 'repairing');
        $waitingMode = $status === 'cancelled'
            ? 'repair_now'
            : (string) $request->input('waiting_mode', $request->boolean('waiting_for_parts') ? 'parts' : 'repair_now');
        $isWaiting = in_array($waitingMode, ['parts', 'wait_repair'], true);
        if (! in_array($repair->status, ['pending', 'repairing'], true)) {
            throw ValidationException::withMessages(['status' => 'Phiếu này không còn trong giai đoạn tiếp nhận hoặc đang sửa.']);
        }

        $wasWaitingForParts = (bool) RepairTimeline::query()
            ->where('repair_id', $repair->id)
            ->latest('id')
            ->value('waiting_for_parts');
        $waitingForParts = $status !== 'cancelled' && $isWaiting;

        DB::transaction(function () use ($request, $repair, $status, $waitingMode, $wasWaitingForParts, $waitingForParts): void {
            $progressIssues = $request->input('issue', []);
            $repairChanges = ['status' => $status];
            if ($request->has('note')) {
                $repairChanges['note'] = $request->input('note');
            }
            if ($progressIssues !== []) {
                $repairChanges['issue'] = array_values(array_unique(array_merge($repair->issue ?? [], $progressIssues)));
            }
            $repair->update($repairChanges);

            /*
            |--------------------------------------------------------------------------
            | Tiêu đề timeline
            |--------------------------------------------------------------------------
            */

            $titles = [
                'cancelled' => 'Đã hủy phiếu sửa',
            ];
            $title = $status === 'cancelled'
                ? $titles['cancelled']
                : ($waitingMode === 'parts'
                    ? 'Chờ linh kiện'
                    : ($waitingMode === 'wait_repair'
                        ? 'Tạm chờ sửa'
                        : ($wasWaitingForParts ? 'Tiếp tục sửa sau khi chờ' : 'Đang sửa')));

            $timeline = RepairTimeline::create([

                'repair_id' =>
                    $repair->id,

                'user_id' =>
                    auth()->id(),

                'status' => $status,

                'title' => $title,

                'description' =>
                    $request->input('description'),
                'issue' => $request->input('issue', []),
                'parts_needed' => $waitingMode === 'parts' ? $request->input('parts_needed') : null,
                'expected_days' => $waitingMode === 'parts' ? $request->input('expected_days') : null,
                'waiting_for_parts' => $waitingForParts,
                'waiting_mode' => $waitingMode,
            ]);

            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $image) {
                    $path = $image->store('repairs', 'public');
                    RepairImage::create([
                        'repair_id' => $repair->id,
                        'timeline_id' => $timeline->id,
                        'image_path' => $path,
                    ]);
                }
            }
        });

        $statusLabel = $status === 'cancelled'
            ? 'đã hủy phiếu'
            : ($waitingMode === 'parts' ? 'đang chờ linh kiện' : ($waitingMode === 'wait_repair' ? 'tạm chờ sửa' : 'đang sửa'));
        $this->notifyRepairEvent($repair, 'Cập nhật phiếu sửa ' . $repair->code, 'Phiếu ' . $repair->code . ' chuyển sang trạng thái ' . $statusLabel . '.', $status === 'cancelled' ? 'warning' : 'repair');

        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }

        return back();
    }

    /** Linh kiện/quà tặng đang chọn dở của phiếu chưa hoàn tất. */
    public function draftParts(Repair $repair): JsonResponse
    {
        $draft = json_decode((string) DB::table('repairs')->where('id', $repair->id)->value('draft_parts'), true);

        return response()->json([
            'parts' => $draft['parts'] ?? [],
            'gifts' => $draft['gifts'] ?? [],
        ]);
    }

    /** Ghi nhớ lựa chọn để lần sau mở lại không phải chọn lại. Chưa trừ kho. */
    public function saveDraftParts(Request $request, Repair $repair): JsonResponse
    {
        $rules = [];
        foreach (['parts', 'gifts'] as $key) {
            $rules += [
                $key => ['present', 'array', 'max:100'],
                "$key.*._key" => ['nullable', 'string', 'max:100'],
                "$key.*.is_external" => ['nullable', 'boolean'],
                "$key.*.product_id" => ['nullable', 'integer'],
                "$key.*.variant_id" => ['nullable', 'integer'],
                "$key.*.imei_id" => ['nullable', 'integer'],
                "$key.*.product_name" => ['required', 'string', 'max:500'],
                "$key.*.sku" => ['nullable', 'string', 'max:255'],
                "$key.*.stock" => ['nullable', 'numeric'],
                "$key.*.quantity" => ['required', 'integer', 'min:1'],
                "$key.*.unit_price" => ['nullable', 'numeric', 'min:0'],
                "$key.*.sell_price" => ['nullable', 'numeric'],
                "$key.*.cost_price" => ['nullable', 'numeric'],
            ];
        }
        $data = $request->validate($rules);

        if (in_array($repair->status, ['pending', 'repairing'], true)) {
            $draft = ['parts' => array_values($data['parts'] ?? []), 'gifts' => array_values($data['gifts'] ?? [])];
            // Ghi thẳng cột nháp: không kích hoạt tính lại công nợ/điểm của phiếu.
            DB::table('repairs')->where('id', $repair->id)->update([
                'draft_parts' => $draft['parts'] || $draft['gifts'] ? json_encode($draft, JSON_UNESCAPED_UNICODE) : null,
            ]);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Mở lại phiếu đã hoàn tất nhưng CHƯA trả khách để sửa lại quá trình sửa.
     * Hoàn kho linh kiện đã xuất và giữ chúng làm lựa chọn sẵn; lúc này chưa thu tiền nên không có công nợ để đảo.
     */
    public function reopen(Repair $repair): JsonResponse
    {
        $timeline = DB::transaction(function () use ($repair): RepairTimeline {
            $locked = Repair::query()->lockForUpdate()->findOrFail($repair->id);
            if ($locked->status !== 'done') {
                throw ValidationException::withMessages(['status' => 'Chỉ phiếu đã hoàn tất và chưa trả khách mới sửa lại được.']);
            }

            $draft = ['parts' => [], 'gifts' => []];
            foreach ($locked->parts()->get() as $part) {
                $isGift = str_starts_with((string) $part->product_name, 'Quà tặng: ');
                $isExternal = ! $part->product_id;
                $stock = null;

                if ($this->releaseImeiPart($part)) {
                    $stock = 1;
                } else {
                    app(StockBatchAllocator::class)->restore($part);
                    if ($part->variant_id) {
                        $variant = ProductVariant::query()->lockForUpdate()->find($part->variant_id);
                        $variant?->increment('stock', (int) $part->quantity);
                        $stock = $variant?->stock;
                    }
                    if ($part->product_id) {
                        $product = Product::withTrashed()->lockForUpdate()->find($part->product_id);
                        $product?->increment('stock', (int) $part->quantity);
                        $stock ??= $product?->stock;
                    }
                }

                $price = (float) $part->unit_price;
                $line = [
                    'product_id' => $part->product_id,
                    'variant_id' => $part->variant_id,
                    'imei_id' => $part->imei_id,
                    'product_name' => preg_replace('/^(Quà tặng|Linh kiện ngoài kho): /u', '', (string) $part->product_name),
                    'sku' => $part->sku,
                    'stock' => $stock,
                    'quantity' => (int) $part->quantity,
                    'unit_price' => $price,
                    'sell_price' => $price,
                    'cost_price' => (float) $part->cost_price,
                ];
                if ($isExternal) {
                    $line['is_external'] = true;
                    $line['_key'] = 'external-' . $part->id;
                }
                $draft[$isGift ? 'gifts' : 'parts'][] = $line;
            }

            $locked->parts()->delete();
            $locked->update([
                'status' => 'repairing',
                'completed_at' => null,
                'parts_total' => 0,
                'final_cost' => 0,
            ]);
            DB::table('repairs')->where('id', $locked->id)->update([
                'draft_parts' => $draft['parts'] || $draft['gifts'] ? json_encode($draft, JSON_UNESCAPED_UNICODE) : null,
            ]);

            return RepairTimeline::query()->create([
                'repair_id' => $locked->id,
                'user_id' => auth()->id(),
                'status' => 'repairing',
                'title' => 'Mở lại để sửa',
                'description' => 'Mở lại phiếu đã hoàn tất, linh kiện đã xuất được hoàn kho.',
                'waiting_for_parts' => false,
                'waiting_mode' => 'repair_now',
            ]);
        });

        $repair->refresh();
        $this->notifyRepairEvent($repair, 'Mở lại phiếu sửa ' . $repair->code, 'Phiếu ' . $repair->code . ' được mở lại để sửa.');

        return response()->json(['success' => true, 'timeline' => [
            'id' => $timeline->id,
            'title' => $timeline->title,
            'description' => $timeline->description,
            'status' => $timeline->status,
            'issue' => [],
            'parts_needed' => null,
            'waiting_for_parts' => false,
            'waiting_mode' => 'repair_now',
            'expected_days' => null,
            'images' => [],
            'created_at' => $timeline->created_at?->format('d/m/Y H:i'),
            'user' => auth()->user()?->name,
        ]]);
    }

    /** Chỉnh lại nội dung một mốc trong lịch sử sửa (phiếu chưa trả khách, chưa hủy). */
    public function updateTimeline(Request $request, Repair $repair, RepairTimeline $timeline): JsonResponse
    {
        abort_unless((int) $timeline->repair_id === (int) $repair->id, 404);
        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:1000'],
            'issue' => ['present', 'array'],
            'issue.*' => ['string', 'max:255'],
            'parts_needed' => ['nullable', 'string', 'max:1000'],
            'expected_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        if (in_array($repair->status, ['returned', 'cancelled'], true) || ! in_array($timeline->status, ['pending', 'repairing'], true)) {
            throw ValidationException::withMessages(['status' => 'Mốc này không còn sửa được.']);
        }

        DB::transaction(function () use ($repair, $timeline, $data): void {
            $issues = array_values(array_filter($data['issue'] ?? []));
            $removed = array_diff($timeline->issue ?? [], $issues);
            $elsewhere = RepairTimeline::query()->where('repair_id', $repair->id)->where('id', '!=', $timeline->id)->get()
                ->flatMap(fn (RepairTimeline $item) => $item->issue ?? [])->all();

            $changes = ['description' => $data['description'] ?? null, 'issue' => $issues];
            if ($timeline->waiting_for_parts) {
                $changes['parts_needed'] = $data['parts_needed'] ?? null;
                $changes['expected_days'] = $data['expected_days'] ?? null;
            }
            $timeline->update($changes);

            // Lỗi phát sinh trên phiếu đi theo nội dung vừa sửa.
            $merged = array_merge(array_diff($repair->issue ?? [], array_diff($removed, $elsewhere)), $issues);
            $repair->update(['issue' => array_values(array_unique($merged))]);
        });

        return response()->json(['success' => true, 'issue' => $repair->issue]);
    }

    /** Hoàn tất sửa, ghi nhận linh kiện và trừ kho. */
    public function complete(Request $request, Repair $repair): JsonResponse
    {
        $data = $request->validate([
            'billing_type' => ['required', 'in:service,warranty'],
            'decline_warranty' => ['nullable', 'boolean'],
            'decline_reason' => ['nullable', 'required_if:decline_warranty,1', 'string', 'min:5', 'max:2000'],
            'parts' => ['nullable', 'array'],
            'parts.*.product_id' => ['nullable', 'required_unless:parts.*.is_external,true,1', 'integer', 'exists:products,id'],
            'parts.*.is_external' => ['nullable', 'boolean'],
            'parts.*.product_name' => ['nullable', 'string', 'max:255'],
            'parts.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'parts.*.imei_id' => ['nullable', 'integer', 'exists:product_imeis,id'],
            'parts.*.quantity' => ['required', 'integer', 'min:1'],
            'parts.*.unit_price' => ['required', 'numeric', 'min:0'],
            'parts.*.is_gift' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'labor_cost' => ['required', 'numeric', 'min:0'],
            'surcharge' => ['required', 'numeric', 'min:0'],
            'warranty_covered_amount' => ['nullable', 'numeric', 'min:0'],
            'repair_warranty_days' => ['required', 'integer', 'min:0', 'max:3650'],
        ]);

        if (! in_array($repair->status, ['pending', 'repairing'], true)) {
            throw ValidationException::withMessages(['status' => 'Chỉ phiếu mới tiếp nhận hoặc đang sửa mới có thể hoàn tất.']);
        }
        $latestProgress = RepairTimeline::query()->where('repair_id', $repair->id)->latest('id');
        $waitingMode = $latestProgress->value('waiting_mode');
        if ($waitingMode ? in_array($waitingMode, ['parts', 'wait_repair'], true) : (bool) $latestProgress->value('waiting_for_parts')) {
            throw ValidationException::withMessages(['status' => 'Phiếu đang tạm chờ. Hãy mở lại tiến trình và xác nhận tiếp tục sửa trước khi hoàn tất.']);
        }

        $completed = DB::transaction(function () use ($repair, $data): Repair {
            $repair = Repair::query()->with('customer')->lockForUpdate()->findOrFail($repair->id);
            if (! in_array($repair->status, ['pending', 'repairing'], true)) {
                throw ValidationException::withMessages(['status' => 'Phiếu sửa đã được cập nhật ở nơi khác.']);
            }
            $latestProgress = RepairTimeline::query()->where('repair_id', $repair->id)->latest('id');
            $waitingMode = $latestProgress->value('waiting_mode');
            if ($waitingMode ? in_array($waitingMode, ['parts', 'wait_repair'], true) : (bool) $latestProgress->value('waiting_for_parts')) {
                throw ValidationException::withMessages(['status' => 'Phiếu đang tạm chờ. Hãy mở lại tiến trình và xác nhận tiếp tục sửa trước khi hoàn tất.']);
            }

            $hasWarrantySource = filled($repair->warranty_source_type) && filled($repair->warranty_source_id);
            $declineWarranty = (bool) ($data['decline_warranty'] ?? false);
            $warranty = null;
            if ($declineWarranty) {
                if ($data['billing_type'] === 'warranty') {
                    throw ValidationException::withMessages(['decline_reason' => 'Không thể từ chối bảo hành đồng thời xử lý phiếu theo diện bảo hành.']);
                }
                if (! $hasWarrantySource || $repair->warranty_status === 'declined') {
                    throw ValidationException::withMessages(['decline_reason' => 'Phiếu này không có căn cứ bảo hành hợp lệ để từ chối.']);
                }
                $this->voidWarrantySource($repair, $data['decline_reason']);
            } elseif ($data['billing_type'] === 'warranty') {
                if (! $hasWarrantySource || ! $repair->customer) {
                    throw ValidationException::withMessages(['billing_type' => 'Phiếu chưa có căn cứ bảo hành hợp lệ.']);
                }
                $warranty = $this->resolveWarrantySource(
                    $repair->customer,
                    $repair->warranty_source_type,
                    (int) $repair->warranty_source_id,
                    (string) ($repair->imei ?: $repair->serial ?: ''),
                );
            }

            $repair->parts()->delete();
            $partsTotal = 0.0;
            $allowNegativeStock = filter_var(setting('allow_negative_stock', false), FILTER_VALIDATE_BOOLEAN);
            foreach ($data['parts'] ?? [] as $line) {
                // Linh kiện ngoài kho (không có trong danh sách sản phẩm): chỉ ghi tên + giá thay thế khách trả.
                // Không đụng tồn kho; giá vốn = giá thu nên khoản này thu hộ, KHÔNG sinh lãi trong mọi báo cáo.
                if (! empty($line['is_external'])) {
                    $name = trim((string) ($line['product_name'] ?? ''));
                    if ($name === '') {
                        throw ValidationException::withMessages(['parts' => 'Vui lòng nhập tên linh kiện ngoài kho.']);
                    }
                    $externalPrice = (float) $line['unit_price'];
                    $externalQty = (int) $line['quantity'];
                    $partsTotal += $externalPrice * $externalQty;
                    RepairPart::query()->create([
                        'repair_id' => $repair->id,
                        'product_id' => null,
                        'variant_id' => null,
                        'product_name' => 'Linh kiện ngoài kho: ' . $name,
                        'sku' => null,
                        'quantity' => $externalQty,
                        'unit_price' => $externalPrice,
                        'cost_price' => $externalPrice,
                        'subtotal' => $externalPrice * $externalQty,
                    ]);
                    continue;
                }
                $product = Product::query()->lockForUpdate()->findOrFail($line['product_id']);
                if (! $product->is_active) {
                    throw ValidationException::withMessages(['parts' => "Sản phẩm {$product->name} không thể dùng làm linh kiện xuất kho."]);
                }

                // Linh kiện quản lý theo IMEI/serial: mỗi dòng là đúng một chiếc, xuất theo IMEI đã chọn.
                if ($product->product_type === 'imei' || $product->manage_stock_by_serial) {
                    $imei = ! empty($line['imei_id']) ? ProductImei::query()->lockForUpdate()->find($line['imei_id']) : null;
                    if (! $imei || (int) $imei->product_id !== (int) $product->id) {
                        throw ValidationException::withMessages(['parts' => "Vui lòng chọn IMEI/serial của {$product->name}."]);
                    }
                    if ((int) $line['quantity'] !== 1) {
                        throw ValidationException::withMessages(['parts' => "Linh kiện {$product->name} theo IMEI chỉ xuất từng chiếc."]);
                    }
                    if ($imei->status !== ProductImei::STATUS_IN_STOCK) {
                        throw ValidationException::withMessages(['parts' => 'IMEI/serial ' . ($imei->imei ?: $imei->serial) . ' không còn trong kho.']);
                    }

                    $isGift = (bool) ($line['is_gift'] ?? false);
                    $unitPrice = $isGift ? 0.0 : (float) $line['unit_price'];
                    $partsTotal += $unitPrice;
                    $imeiVariant = $imei->variant_id ? ProductVariant::query()->find($imei->variant_id) : null;
                    RepairPart::query()->create([
                        'repair_id' => $repair->id,
                        'product_id' => $product->id,
                        'variant_id' => $imei->variant_id,
                        'imei_id' => $imei->id,
                        'product_name' => ($isGift ? 'Quà tặng: ' : '') . $product->name . ($imeiVariant ? ' · ' . collect($imeiVariant->attributes ?? [])->values()->implode(' / ') : '') . ' · ' . ($imei->imei ?: $imei->serial),
                        'sku' => $imeiVariant?->sku ?: $product->sku,
                        'quantity' => 1,
                        'unit_price' => $unitPrice,
                        'cost_price' => (float) $imei->cost_price,
                        'subtotal' => $unitPrice,
                    ]);
                    $imei->update(['status' => ProductImei::STATUS_SOLD, 'sold_at' => now()]);
                    app(ImeiStockSynchronizer::class)->sync($product);
                    continue;
                }

                $variantId = $line['variant_id'] ?? null;
                $hasVariants = $product->variants()->where('is_active', true)->exists();
                $variant = null;
                $batchAllocator = app(StockBatchAllocator::class);
                if ($variantId) {
                    $variant = ProductVariant::query()->where('product_id', $product->id)->where('is_active', true)->lockForUpdate()->findOrFail($variantId);
                    if (! $allowNegativeStock && ($variant->stock < $line['quantity'] || $product->stock < $line['quantity'])) {
                        throw ValidationException::withMessages(['parts' => "Tồn kho của {$product->name} không đủ."]);
                    }
                    if (! $allowNegativeStock
                        && $batchAllocator->hasAnyBatch($product->id, $variant->id)
                        && $batchAllocator->availableQuantity($product->id, $variant->id) < $line['quantity']) {
                        throw ValidationException::withMessages(['parts' => "Tồn kho theo lô của {$product->name} không đủ."]);
                    }
                    $variant->decrement('stock', $line['quantity']);
                    $product->decrement('stock', $line['quantity']);
                } else {
                    if ($hasVariants) {
                        throw ValidationException::withMessages(['parts' => "Vui lòng chọn biến thể cho {$product->name}."]);
                    }
                    if (! $allowNegativeStock && $product->stock < $line['quantity']) {
                        throw ValidationException::withMessages(['parts' => "Tồn kho của {$product->name} không đủ."]);
                    }
                    if (! $allowNegativeStock
                        && $batchAllocator->hasAnyBatch($product->id, null)
                        && $batchAllocator->availableQuantity($product->id, null) < $line['quantity']) {
                        throw ValidationException::withMessages(['parts' => "Tồn kho theo lô của {$product->name} không đủ."]);
                    }
                    $product->decrement('stock', $line['quantity']);
                }

                $isGift = (bool) ($line['is_gift'] ?? false);
                $unitPrice = $isGift ? 0.0 : (float) $line['unit_price'];
                $subtotal = $unitPrice * (int) $line['quantity'];
                $partsTotal += $subtotal;
                $repairPart = RepairPart::query()->create([
                    'repair_id' => $repair->id,
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'product_name' => ($isGift ? 'Quà tặng: ' : '') . $product->name . ($variant ? ' · ' . collect($variant->attributes ?? [])->values()->implode(' / ') : ''),
                    'sku' => $variant?->sku ?: $product->sku,
                    'quantity' => $line['quantity'],
                    'unit_price' => $unitPrice,
                    'cost_price' => 0,
                    'subtotal' => $subtotal,
                ]);

                // Trừ lô FIFO cùng lúc với cột tồn, để tồn theo lô không lệch với tồn tổng.
                // Hàng chưa có lô nào thì allocate() không làm gì và vẫn chỉ trừ cột tồn.
                $allocation = $batchAllocator->allocate($repairPart, (int) $product->id, $variant?->id, (int) $line['quantity']);
                $fallbackCost = (float) ($variant?->cost_price ?? $product->cost_price ?? 0);
                $unallocatedQuantity = max(0, (int) $line['quantity'] - $allocation['allocated_quantity']);
                $repairPart->update(['cost_price' => round(($allocation['total_cost'] + $unallocatedQuantity * $fallbackCost) / (int) $line['quantity'], 2)]);
            }

            $labor = (float) $data['labor_cost'];
            $surcharge = (float) $data['surcharge'];
            $grossTotal = $partsTotal + $labor + $surcharge;
            $coveredAmount = $data['billing_type'] === 'warranty' && ! $declineWarranty
                ? min($grossTotal, (float) ($data['warranty_covered_amount'] ?? 0))
                : 0.0;
            $discount = min(max(0, $grossTotal - $coveredAmount), (float) ($data['discount_amount'] ?? 0));
            $total = max(0, $grossTotal - $coveredAmount - $discount);
            $finalType = $data['billing_type'] === 'warranty' && ! $declineWarranty ? 'warranty' : 'repair';
            $warrantyStatus = $declineWarranty ? 'declined' : ($finalType === 'warranty' ? 'accepted' : ($hasWarrantySource ? 'service' : null));
            $repair->update([
                'intake_type' => $finalType,
                'warranty_status' => $warrantyStatus,
                'warranty_expires_at' => $warranty['expires_at'] ?? $repair->warranty_expires_at,
                'warranty_declined_at' => $declineWarranty ? now() : $repair->warranty_declined_at,
                'warranty_decline_reason' => $declineWarranty ? $data['decline_reason'] : $repair->warranty_decline_reason,
                'parts_total' => $partsTotal,
                'labor_cost' => $labor,
                'surcharge' => $surcharge,
                'final_cost' => $total,
                'discount_amount' => $discount,
                'note' => array_key_exists('note', $data) ? $data['note'] : $repair->note,
                'warranty_covered_amount' => $coveredAmount,
                'repair_warranty_days' => (int) $data['repair_warranty_days'],
                'status' => 'done',
                'completed_at' => now(),
            ]);
            DB::table('repairs')->where('id', $repair->id)->update(['draft_parts' => null]);
            RepairTimeline::query()->create([
                'repair_id' => $repair->id,
                'user_id' => auth()->id(),
                'status' => 'done',
                'title' => 'Hoàn tất sửa',
                'description' => 'Linh kiện: ' . number_format($partsTotal, 0, ',', '.') . 'đ · Công sửa: ' . number_format($labor, 0, ',', '.') . 'đ · Phụ phí: ' . number_format($surcharge, 0, ',', '.') . 'đ'
                    . ($finalType === 'warranty' ? ' · Loại xử lý: bảo hành' : ' · Loại xử lý: sửa dịch vụ')
                    . ($coveredAmount > 0 ? ' · Tổng chi phí: ' . number_format($grossTotal, 0, ',', '.') . 'đ · Được bảo hành: ' . number_format($coveredAmount, 0, ',', '.') . 'đ' : '')
                    . ($discount > 0 ? ' · Giảm giá: ' . number_format($discount, 0, ',', '.') . 'đ' : '')
                    . ' · Khách thanh toán: ' . number_format($total, 0, ',', '.') . 'đ'
                    . ($declineWarranty ? ' · Từ chối bảo hành: ' . $data['decline_reason'] : '')
                    . ($data['repair_warranty_days'] > 0 ? ' · Bảo hành lần sửa: ' . $data['repair_warranty_days'] . ' ngày từ lúc trả máy' : ''),
            ]);
            return $repair;
        });

        $this->notifyRepairEvent($completed, 'Đã hoàn tất sửa chữa', 'Phiếu ' . $completed->code . ' (' . $completed->device_name . ') đã hoàn tất, tổng chi phí ' . number_format((float) $completed->final_cost, 0, ',', '.') . ' đ.');

        return response()->json(['success' => true, 'repair_id' => $completed->id]);
    }

    /** Thu tiền theo modal POS và chuyển sang đã trả khách. */
    public function returnToCustomer(Request $request, Repair $repair): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', 'in:cash,bank,card,mixed'],
            'paid_amount' => ['required', 'numeric', 'min:0'],
            'cash_received_amount' => ['nullable', 'numeric', 'min:0'],
            'bank_received_amount' => ['nullable', 'numeric', 'min:0'],
            'bank_account' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:1000'],
            'pay_old_debt' => ['nullable', 'boolean'],
        ]);
        if ($data['payment_method'] === 'mixed') {
            $cashPart = (float) ($data['cash_received_amount'] ?? 0);
            $bankPart = (float) ($data['bank_received_amount'] ?? 0);
            if ($cashPart <= 0 || $bankPart <= 0 || abs($cashPart + $bankPart - (float) $data['paid_amount']) >= 0.01) {
                throw ValidationException::withMessages(['paid_amount' => 'Tiền mặt và chuyển khoản phải lớn hơn 0 và cộng lại bằng tổng số tiền đã nhận.']);
            }
        }
        if ($repair->status !== 'done') {
            throw ValidationException::withMessages(['status' => 'Chỉ phiếu đã hoàn tất sửa mới có thể trả khách.']);
        }

        DB::transaction(function () use ($repair, $data): void {
            $repair = Repair::query()->with('customer')->lockForUpdate()->findOrFail($repair->id);
            if ($repair->status !== 'done') {
                throw ValidationException::withMessages(['status' => 'Phiếu sửa đã được cập nhật ở nơi khác.']);
            }
            $customer = $repair->customer;
            if ($customer) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            }
            $total = (float) $repair->final_cost;
            $paid = (float) $data['paid_amount'];
            if (! $customer && $paid < $total) {
                throw ValidationException::withMessages(['paid_amount' => 'Khách lẻ cần thanh toán đủ trước khi trả máy.']);
            }

            $newDebt = $customer ? max(0, $total - min($total, $paid)) : 0;
            $oldDebtPaid = $customer && ($data['pay_old_debt'] ?? false)
                ? min((float) $customer->debt_balance, max(0, $paid - $total))
                : 0;
            if ($newDebt > 0) {
                CustomerDebt::query()->create([
                    'customer_id' => $customer->id,
                    'type' => 'increase',
                    'amount' => $newDebt,
                    'source_type' => Repair::class,
                    'source_id' => $repair->id,
                    'note' => 'Còn thiếu khi thanh toán phiếu sửa ' . $repair->code,
                ]);
                $customer->increment('debt_balance', $newDebt);
            }
            if ($oldDebtPaid > 0) {
                CustomerDebt::query()->create([
                    'customer_id' => $customer->id,
                    'type' => 'decrease',
                    'amount' => $oldDebtPaid,
                    'source_type' => Repair::class,
                    'source_id' => $repair->id,
                    'note' => 'Trích tiền thừa phiếu sửa ' . $repair->code . ' để thanh toán nợ cũ',
                ]);
                $customer->decrement('debt_balance', $oldDebtPaid);
            }
            $change = max(0, $paid - $total - $oldDebtPaid);
            $returnedAt = now();
            $repairWarrantyExpiresAt = (int) $repair->repair_warranty_days > 0
                ? $returnedAt->copy()->addDays((int) $repair->repair_warranty_days)
                : null;
            $repair->update([
                'status' => 'returned',
                'paid_amount' => $paid,
                'change_amount' => $change,
                'payment_method' => $data['payment_method'],
                'cash_received_amount' => match ($data['payment_method']) {
                    'mixed' => (float) $data['cash_received_amount'],
                    'cash' => $paid,
                    default => 0,
                },
                'bank_received_amount' => match ($data['payment_method']) {
                    'mixed' => (float) $data['bank_received_amount'],
                    'bank', 'card' => $paid,
                    default => 0,
                },
                'bank_account' => in_array($data['payment_method'], ['bank', 'mixed'], true) ? ($data['bank_account'] ?? null) : null,
                'payment_note' => $data['note'] ?? null,
                'returned_at' => now(),
                // Tiền thu khi trả máy được tính vào ca đang mở của người thu (nếu có).
                'work_shift_id' => WorkShift::currentFor(auth()->id())?->id,
                'repair_warranty_started_at' => $repair->repair_warranty_days > 0 ? $returnedAt : null,
                'repair_warranty_expires_at' => $repairWarrantyExpiresAt,
                'warranty_status' => $repair->intake_type === 'warranty' ? 'accepted' : $repair->warranty_status,
            ]);
            RepairTimeline::query()->create([
                'repair_id' => $repair->id,
                'user_id' => auth()->id(),
                'status' => 'returned',
                'title' => 'Đã trả khách',
                'description' => 'Đã thu ' . number_format($paid, 0, ',', '.') . 'đ · ' . ($data['payment_method'] === 'mixed'
                        ? 'Tiền mặt ' . number_format((float) $data['cash_received_amount'], 0, ',', '.') . 'đ + chuyển khoản ' . number_format((float) $data['bank_received_amount'], 0, ',', '.') . 'đ'
                        : $data['payment_method'])
                    . ($change > 0 ? ' · Tiền thừa ' . number_format($change, 0, ',', '.') . 'đ' : '')
                    . ($repairWarrantyExpiresAt ? ' · Bảo hành sửa chữa đến ' . $repairWarrantyExpiresAt->format('d/m/Y') : '')
                    . (! empty($data['note']) ? ' · ' . $data['note'] : ''),
            ]);
        });

        $repair->refresh();
        $this->notifyRepairEvent($repair, 'Đã trả máy cho khách', 'Phiếu ' . $repair->code . ' (' . $repair->device_name . ') đã thanh toán và trả khách.');

        return response()->json(['success' => true]);
    }

    /** Hủy phiếu đã hoàn tất/trả khách, đảo kho và công nợ để báo cáo không ghi nhận giao dịch này. */
    public function cancelCompleted(Request $request, Repair $repair): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        DB::transaction(function () use ($repair, $data): void {
            $locked = Repair::query()->lockForUpdate()->findOrFail($repair->id);
            if (! in_array($locked->status, ['done', 'returned'], true)) {
                throw ValidationException::withMessages(['status' => 'Chỉ phiếu đã hoàn tất hoặc đã trả khách mới được hủy tại đây.']);
            }
            $dependent = Repair::query()->where('warranty_source_type', 'repair')->where('warranty_source_id', $locked->id)->where('id', '!=', $locked->id)->whereNull('deleted_at')->first(['code']);
            if ($dependent) {
                throw ValidationException::withMessages(['status' => "Phiếu {$locked->code} đang là căn cứ bảo hành cho {$dependent->code}, chưa thể hủy."]);
            }
            foreach ($locked->parts()->get() as $part) {
                if ($this->releaseImeiPart($part)) {
                    continue;
                }
                app(StockBatchAllocator::class)->restore($part);
                if ($part->variant_id) ProductVariant::query()->lockForUpdate()->find($part->variant_id)?->increment('stock', (int) $part->quantity);
                if ($part->product_id) Product::withTrashed()->lockForUpdate()->find($part->product_id)?->increment('stock', (int) $part->quantity);
            }
            $debtRows = CustomerDebt::query()->where('source_type', Repair::class)->where('source_id', $locked->id)->get();
            if ($debtRows->isNotEmpty() && $locked->customer_id) {
                $net = (float) $debtRows->where('type', 'increase')->sum('amount') - (float) $debtRows->where('type', 'decrease')->sum('amount');
                $customer = Customer::withTrashed()->lockForUpdate()->find($locked->customer_id);
                if ($customer && abs($net) > 0) $customer->forceFill(['debt_balance' => max(0, (float) $customer->debt_balance - $net)])->save();
            }
            CustomerDebt::query()->where('source_type', Repair::class)->where('source_id', $locked->id)->delete();
            $locked->update(['status' => 'cancelled', 'repair_warranty_voided_at' => now(), 'repair_warranty_void_reason' => $data['reason']]);
            RepairTimeline::query()->create([
                'repair_id' => $locked->id,
                'user_id' => auth()->id(),
                'status' => 'cancelled',
                'title' => 'Hủy phiếu đã hoàn tất · Đã hoàn kho và đảo công nợ',
                'description' => $data['reason'],
            ]);
        });
        $repair->refresh();
        $this->notifyRepairEvent($repair, 'Đã hủy phiếu sửa ' . $repair->code, 'Phiếu ' . $repair->code . ' đã hủy; linh kiện đã hoàn kho.', 'warning');
        return response()->json(['success' => true]);
    }

    /** Đánh dấu một lần tiếp nhận bảo hành bị từ chối và vô hiệu hóa hạn gốc. */
    public function declineWarranty(Request $request, Repair $repair): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $declined = DB::transaction(function () use ($repair, $data): Repair {
            $claim = Repair::query()->with('customer')->lockForUpdate()->findOrFail($repair->id);
            if (! in_array($claim->status, ['pending', 'repairing'], true) || ! filled($claim->warranty_source_type) || ! filled($claim->warranty_source_id)) {
                throw ValidationException::withMessages(['reason' => 'Chỉ phiếu bảo hành đang tiếp nhận hoặc sửa mới được từ chối.']);
            }
            if ($claim->warranty_status === 'declined') {
                throw ValidationException::withMessages(['reason' => 'Yêu cầu bảo hành này đã được từ chối.']);
            }
            if (! $claim->customer) {
                throw ValidationException::withMessages(['reason' => 'Phiếu chưa có khách hàng để xác minh căn cứ bảo hành.']);
            }

            $this->resolveWarrantySource(
                $claim->customer,
                $claim->warranty_source_type,
                (int) $claim->warranty_source_id,
                (string) ($claim->imei ?: $claim->serial ?: ''),
            );

            $this->voidWarrantySource($claim, $data['reason']);

            $claim->update([
                'status' => 'cancelled',
                'warranty_status' => 'declined',
                'warranty_declined_at' => now(),
                'warranty_decline_reason' => $data['reason'],
            ]);
            RepairTimeline::query()->create([
                'repair_id' => $claim->id,
                'user_id' => auth()->id(),
                'status' => 'cancelled',
                'title' => 'Từ chối bảo hành · kết thúc phiếu',
                'description' => $data['reason'],
            ]);

            return $claim;
        });

        $this->notifyRepairEvent(
            $declined,
            'Đã từ chối yêu cầu bảo hành',
            'Phiếu ' . $declined->code . ' bị từ chối bảo hành. Hạn bảo hành gốc đã bị vô hiệu hóa.',
            'warning'
        );

        return response()->json(['success' => true]);
    }

    /** Lưu lý do từ chối và vô hiệu hóa hạn bảo hành trên giao dịch gốc. */
    /** Trả IMEI/serial của linh kiện về kho khi hủy/xóa phiếu. Trả về true nếu là dòng linh kiện IMEI. */
    private function releaseImeiPart(RepairPart $part): bool
    {
        if (! $part->imei_id) {
            return false;
        }
        $imei = ProductImei::withTrashed()->lockForUpdate()->find($part->imei_id);
        if ($imei && $imei->status === ProductImei::STATUS_SOLD) {
            $imei->update(['status' => ProductImei::STATUS_IN_STOCK, 'sold_at' => null]);
            app(ImeiStockSynchronizer::class)->sync((int) $part->product_id);
        }

        return true;
    }

    private function ensureImeiHasNoOpenRepair(?string $imei, ?int $exceptRepairId = null): void
    {
        $identifier = mb_strtolower(trim((string) $imei));
        if ($identifier === '') {
            return;
        }

        $openRepair = Repair::query()
            ->whereIn('status', ['pending', 'repairing'])
            ->where(fn ($query) => $query
                ->whereRaw('LOWER(imei) = ?', [$identifier])
                ->orWhereRaw('LOWER(serial) = ?', [$identifier]))
            ->when($exceptRepairId, fn ($query) => $query->where('id', '!=', $exceptRepairId))
            ->first(['id', 'code']);

        if ($openRepair) {
            throw ValidationException::withMessages([
                'imei' => "IMEI/Serial này đã có phiếu {$openRepair->code} chưa hoàn tất. Hãy tiếp tục cập nhật phiếu hiện tại.",
            ]);
        }
    }

    private function voidWarrantySource(Repair $claim, string $reason): void
    {
        if ($claim->warranty_source_type === 'sale_item') {
            $saleItem = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sale_items.id', $claim->warranty_source_id)
                ->where(fn ($query) => $query->where('sales.customer_id', $claim->customer_id)->orWhereNull('sales.customer_id'))
                ->lockForUpdate()
                ->first(['sale_items.product_imei_id']);
            if (! $saleItem?->product_imei_id) {
                throw ValidationException::withMessages(['decline_reason' => 'Không tìm thấy thiết bị gốc để vô hiệu hóa bảo hành.']);
            }
            $imei = ProductImei::query()->lockForUpdate()->findOrFail($saleItem->product_imei_id);
            if ($imei->customer_warranty_voided_at) {
                throw ValidationException::withMessages(['decline_reason' => 'Hạn bảo hành mua hàng đã bị vô hiệu trước đó.']);
            }
            $imei->update([
                'customer_warranty_voided_at' => now(),
                'customer_warranty_void_reason' => $reason,
                'customer_warranty_voided_by' => auth()->id(),
            ]);
            return;
        }

        if ($claim->warranty_source_type === 'repair') {
            $sourceRepair = Repair::query()->where('customer_id', $claim->customer_id)->lockForUpdate()->findOrFail($claim->warranty_source_id);
            if ($sourceRepair->repair_warranty_voided_at) {
                throw ValidationException::withMessages(['decline_reason' => 'Hạn bảo hành sửa chữa đã bị vô hiệu trước đó.']);
            }
            $sourceRepair->update([
                'repair_warranty_voided_at' => now(),
                'repair_warranty_void_reason' => $reason,
                'repair_warranty_voided_by' => auth()->id(),
            ]);
            return;
        }

        throw ValidationException::withMessages(['decline_reason' => 'Không xác định được nguồn bảo hành để vô hiệu hóa.']);
    }

    /** Xác minh quyền bảo hành trên giao dịch mua hoặc phiếu sửa gốc. */
    private function resolveWarrantySource(Customer $customer, string $sourceType, int $sourceId, string $imeiCode): array
    {
        if (trim($imeiCode) === '') {
            throw ValidationException::withMessages(['warranty_source_id' => 'Cần có IMEI/Serial để xác minh bảo hành.']);
        }

        if ($sourceType === 'sale_item') {
            $source = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->join('products', 'products.id', '=', 'sale_items.product_id')
                ->leftJoin('product_imeis', 'product_imeis.id', '=', 'sale_items.product_imei_id')
                ->where('sale_items.id', $sourceId)
                ->where(fn ($query) => $query->where('sales.customer_id', $customer->id)->orWhereNull('sales.customer_id'))
                ->where('sales.status', '!=', 'cancelled')
                ->first([
                    'sale_items.id', 'sales.code', 'sales.created_at as purchased_at',
                    'products.warranty_days', 'sale_items.product_imei_id',
                    'product_imeis.imei', 'product_imeis.serial',
                    'product_imeis.customer_warranty_expires_at',
                    'product_imeis.customer_warranty_days',
                    'product_imeis.customer_warranty_voided_at', 'product_imeis.customer_warranty_void_reason',
                ]);

            if (! $source || ! $source->product_imei_id || ! in_array($imeiCode, array_filter([$source->imei, $source->serial]), true)) {
                throw ValidationException::withMessages(['warranty_source_id' => 'Không khớp thiết bị với hóa đơn bảo hành đã chọn.']);
            }

            if ($source->customer_warranty_voided_at) {
                throw ValidationException::withMessages(['warranty_source_id' => 'Hạn bảo hành đã bị vô hiệu: ' . ($source->customer_warranty_void_reason ?: 'không còn hiệu lực')]);
            }

            $expiresAt = $source->customer_warranty_days !== null
                ? ($source->customer_warranty_expires_at
                    ? Carbon::parse($source->customer_warranty_expires_at)
                    : ((int) $source->customer_warranty_days > 0
                        ? Carbon::parse($source->purchased_at)->addDays((int) $source->customer_warranty_days)
                        : null))
                : ($source->customer_warranty_expires_at
                    ? Carbon::parse($source->customer_warranty_expires_at)
                    : ((int) $source->warranty_days > 0
                        ? Carbon::parse($source->purchased_at)->addDays((int) $source->warranty_days)
                        : null));
            if (! $expiresAt || $expiresAt->endOfDay()->lt(now())) {
                throw ValidationException::withMessages(['warranty_source_id' => 'Máy không còn thời hạn bảo hành theo hóa đơn đã chọn.']);
            }

            return [
                'source_type' => 'sale_item',
                'source_id' => $source->id,
                'expires_at' => $expiresAt,
                'reference' => 'hóa đơn ' . $source->code,
            ];
        }

        if ($sourceType === 'repair') {
            $source = Repair::query()
                ->where('id', $sourceId)
                ->where('customer_id', $customer->id)
                ->first();

            if (! $source || ! $source->returned_at || ! in_array($imeiCode, array_filter([$source->imei, $source->serial]), true)) {
                throw ValidationException::withMessages(['warranty_source_id' => 'Không khớp thiết bị với phiếu sửa bảo hành đã chọn.']);
            }
            if ($source->repair_warranty_voided_at) {
                throw ValidationException::withMessages(['warranty_source_id' => 'Hạn bảo hành sửa chữa đã bị vô hiệu: ' . ($source->repair_warranty_void_reason ?: 'không còn hiệu lực')]);
            }
            if (! $source->repair_warranty_expires_at || $source->repair_warranty_expires_at->endOfDay()->lt(now())) {
                throw ValidationException::withMessages(['warranty_source_id' => 'Máy không còn thời hạn bảo hành theo phiếu sửa đã chọn.']);
            }

            return [
                'source_type' => 'repair',
                'source_id' => $source->id,
                'expires_at' => $source->repair_warranty_expires_at,
                'reference' => 'phiếu sửa ' . $source->code,
            ];
        }

        throw ValidationException::withMessages(['warranty_source_id' => 'Nguồn bảo hành không hợp lệ.']);
    }

    private function notifyRepairEvent(Repair $repair, string $title, string $message, string $type = 'repair'): void
    {
        Notification::send(
            NotificationRecipients::withPermission('repairs.view'),
            new SystemNotification(
                $title,
                $message,
                $type,
                route('repairs.index', ['open_repair' => $repair->id], false),
                ['required_permission' => 'repairs.view']
            )
        );
    }



        /**
     * In hóa đơn sửa chữa.
     */
    public function print(
        Repair $repair
    ) {

        $repair->load([
            'images',
        ]);

        $user = auth()->user();
        $canViewCredentials = $user && collect(['repairs.create', 'repairs.edit', 'repairs.complete'])
            ->contains(fn (string $permission): bool => $user->can($permission));

        return view(

            'prints.repair',

            [

                'repair' => $repair,
                'canViewCredentials' => $canViewCredentials,
            ]
        );
    }

        /**
     * Cập nhật phiếu sửa chữa.
     */
    public function update(
        Request $request,
        Repair $repair
    ): RedirectResponse {

        $validated = $request->validate([

            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_conflict_action' => ['nullable', 'in:replace,contact'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:20', Rule::unique('customers', 'phone')->ignore($request->input('customer_id'))],
            'identity_card' => ['nullable', 'string', 'max:20'],
            'contact_phone' => ['nullable', 'string', 'max:20'],
            'warranty_source_type' => ['nullable', 'in:sale_item,repair'],
            'warranty_source_id' => ['nullable', 'integer', 'min:1'],

            'device_name' => [
                'required',
                'string',
                'max:255',
            ],

            'model' => [
                'nullable',
                'string',
                'max:100',
            ],

            'imei' => [
                'nullable',
                'string',
                'max:255',
            ],

            'serial' => ['nullable', 'string', 'max:255'],
            'screen_password' => ['nullable', 'string', 'max:255'],
            'screen_pattern' => ['nullable', 'string', 'max:255'],
            'screen_lock_type' => ['nullable', 'in:pin,password,pattern'],
            'account_type' => ['nullable', 'string', 'max:255'],
            'account_email' => ['nullable', 'string', 'max:255'],
            'account_password' => ['nullable', 'string', 'max:255'],
            'accessories' => ['nullable', 'array'],
            'accessories.*' => ['string', 'max:255'],

            'issue' => [
                'nullable',
                'array',
            ],

            'repair_request' => [
                'nullable',
                'string',
            ],

            'note' => [
                'nullable',
                'string',
            ],

            'estimated_cost' => [
                'nullable', 'numeric', 'min:0',
            ],

            'images.*' => [
                'nullable',
                'image',
                'max:5120',
            ],
        ]);

        $this->applyCustomerPhoneConflictChoice($validated);

        DB::beginTransaction();

        try {

            $this->ensureImeiHasNoOpenRepair($validated['imei'] ?? null, $repair->id);

            $customer = $this->resolveIntakeCustomer($validated, $repair->customer_id ? (int) $repair->customer_id : null);

            $hasWarrantySource = ! empty($validated['warranty_source_type']) && ! empty($validated['warranty_source_id']);
            if ($hasWarrantySource && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'Cần chọn khách hàng để xác nhận bảo hành.']);
            }
            $warranty = $hasWarrantySource
                ? $this->resolveWarrantySource(
                    $customer,
                    $validated['warranty_source_type'],
                    (int) $validated['warranty_source_id'],
                    (string) ($validated['imei'] ?? ''),
                )
                : null;

            $repair->update([

                'customer_id' => $customer?->id,
                'contact_phone' => $validated['contact_phone'] ?? null,

                'device_name' =>
                    $validated['device_name'],

                'model' => $validated['model'] ?? null,

                'imei' =>
                    $validated['imei'] ?? null,

                'serial' => $validated['serial'] ?? null,

                'screen_password' => $validated['screen_password'] ?? null,

                'screen_pattern' => $validated['screen_pattern'] ?? null,

                'screen_lock_type' => $validated['screen_lock_type'] ?? null,

                'account_type' => $validated['account_type'] ?? null,

                'account_email' => $validated['account_email'] ?? null,

                'account_password' => $validated['account_password'] ?? null,

                'issue' =>
                    $validated['issue'] ?? [],

                'accessories' => $validated['accessories'] ?? [],

                'repair_request' =>
                    $validated['repair_request']
                    ?? null,

                'note' =>
                    $validated['note']
                    ?? null,

                'estimated_cost' =>
                    $validated['estimated_cost']
                    ?? null,

                'warranty_source_type' => $warranty['source_type'] ?? null,
                'warranty_source_id' => $warranty['source_id'] ?? null,
                'warranty_expires_at' => $warranty['expires_at'] ?? null,
                'warranty_status' => $warranty ? 'eligible' : null,
                'warranty_declined_at' => null,
                'warranty_decline_reason' => null,

            ]);

            /*
            |--------------------------------------------------------------------------
            | Upload ảnh mới
            |--------------------------------------------------------------------------
            */

            if ($request->hasFile('images')) {

                foreach (
                    $request->file('images')
                    as $image
                ) {

                    $path = $image->store(
                        'repairs',
                        'public'
                    );

                    RepairImage::create([

                        'repair_id' =>
                            $repair->id,

                        'image_path' =>
                            $path,
                    ]);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Timeline
            |--------------------------------------------------------------------------
            */

            RepairTimeline::create([

                'repair_id' =>
                    $repair->id,

                'user_id' =>
                    auth()->id(),

                'status' => $repair->status,

                'title' =>
                    'Cập nhật phiếu sửa',

                'description' =>
                    'Kỹ thuật viên cập nhật thông tin sửa chữa',
            ]);

            DB::commit();

            return back();

        } catch (\Throwable $e) {

            DB::rollBack();

            throw $e;
        }
    }
}
