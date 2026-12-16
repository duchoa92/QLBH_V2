<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\StockImport;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Support\FuzzyMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GlobalSearchController extends Controller
{
    /** Số dòng mặc định mỗi nhóm; bấm "Xem thêm" thì nhóm đó hiện tới EXPANDED_LIMIT dòng. */
    private const LIMIT = 3;

    private const EXPANDED_LIMIT = 50;

    private string $expand = '';

    private function limitFor(string $group): int
    {
        return $this->expand === $group ? self::EXPANDED_LIMIT : self::LIMIT;
    }

    /** Nhóm còn kết quả chưa hiển thị => link xem tất cả. */
    private array $more = [];

    private string $term = '';

    private bool $canLookup = false;

    public function __invoke(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['results' => []]);
        }

        $tokens = FuzzyMatcher::tokens($term);
        if ($tokens === []) {
            return response()->json(['results' => []]);
        }

        $this->term = $term;
        $this->expand = trim((string) $request->query('expand', ''));
        $results = collect();
        $user = $request->user();
        $this->canLookup = $user->can('products.view');

        if ($user->can('products.view')) {
            $results = $results->concat($this->search(
                Product::query()->with(['category:id,name', 'brand:id,name']),
                $tokens, ['name', 'sku', 'model', 'search_text'],
                ['imeis' => ['imei', 'serial']], $this->limitFor('Sản phẩm'),
                fn (Product $p) => [$p->name, $p->sku, $p->model, $p->brand?->name, $p->category?->name],
                fn (Product $p) => $this->result('Sản phẩm', 'product', $p->id, $p->name,
                    $this->summary($p->sku, $p->brand?->name, $this->money($p->sell_price)),
                    route('products.index', ['open_product' => $p->id], false), ['name' => $p->name],
                    $this->badge('Tồn ' . (float) $p->stock, (float) $p->stock > 0 ? 'green' : 'red'),
                    fields: $this->fields([
                        'SKU' => $p->sku,
                        'Model' => $p->model,
                        'Thương hiệu' => $p->brand?->name,
                        'Danh mục' => $p->category?->name,
                        'Giá bán' => $this->money($p->sell_price),
                        'Tồn kho' => (string) (float) $p->stock,
                        'Bảo hành' => $p->warranty_days ? $p->warranty_days . ' ngày' : null,
                    ])),
            ));

            $results = $results->concat($this->search(
                ProductImei::query()->with('product:id,name'),
                $tokens, ['imei', 'serial'], [], $this->limitFor('IMEI / Serial'),
                fn (ProductImei $i) => [$i->imei, $i->serial, $i->product?->name],
                fn (ProductImei $i) => $this->result('IMEI / Serial', 'imei', $i->id, $i->imei ?: $i->serial,
                    $i->product?->name ?: 'Sản phẩm', route('products.index', ['open_imei_product' => $i->product_id], false),
                    ['product_id' => $i->product_id, 'name' => $i->product?->name],
                    match ($i->status) {
                        ProductImei::STATUS_IN_STOCK => $this->badge('Trong kho', 'green'),
                        ProductImei::STATUS_SOLD => $this->badge('Đã bán', 'blue'),
                        default => $this->badge('Đã rời kho', 'slate'),
                    },
                    fields: $this->fields([
                        'Sản phẩm' => $i->product?->name,
                        'IMEI' => $i->imei,
                        'Serial' => $i->serial,
                        'Màu' => $i->color,
                        'Dung lượng' => $i->storage,
                        'Giá bán' => (float) $i->sell_price > 0 ? $this->money($i->sell_price) : null,
                        'Ngày bán' => $this->date($i->sold_at),
                        'BH khách đến' => $this->date($i->customer_warranty_expires_at),
                    ])),
            ));
        }

        if ($user->can('customers.view')) {
            $results = $results->concat($this->search(
                Customer::query(), $tokens, ['full_name', 'phone', 'email', 'code', 'search_text'], [], $this->limitFor('Khách hàng'),
                fn (Customer $c) => [$c->full_name, $c->phone, $c->email, $c->code],
                fn (Customer $c) => $this->result('Khách hàng', 'customer', $c->id, $c->full_name,
                    $this->summary($c->phone, $c->code),
                    route('customers.index', ['open_customer' => $c->id], false), [],
                    (float) $c->debt_balance > 0 ? $this->badge('Nợ ' . $this->money($c->debt_balance), 'amber') : null,
                    fields: $this->fields([
                        'Số điện thoại' => $c->phone,
                        'Mã khách' => $c->code,
                        'Địa chỉ' => $c->address,
                        'Công nợ' => $this->money($c->debt_balance),
                        'Số đơn' => $c->total_orders,
                        'Tổng mua' => $this->money($c->total_spent),
                    ])),
            ));
        }

        if ($user->can('suppliers.view')) {
            $results = $results->concat($this->search(
                Supplier::query(), $tokens, ['name', 'phone', 'email', 'code', 'search_text'], [], $this->limitFor('Nhà cung cấp'),
                fn (Supplier $s) => [$s->name, $s->phone, $s->email, $s->code],
                fn (Supplier $s) => $this->result('Nhà cung cấp', 'supplier', $s->id, $s->name,
                    $this->summary($s->phone, $s->code),
                    route('suppliers.index', ['open_supplier' => $s->id], false), [],
                    (float) $s->debt_balance > 0 ? $this->badge('Nợ ' . $this->money($s->debt_balance), 'amber') : null,
                    fields: $this->fields([
                        'Số điện thoại' => $s->phone,
                        'Mã' => $s->code,
                        'Người liên hệ' => $s->contact_person,
                        'Email' => $s->email,
                        'Địa chỉ' => $s->address,
                        'Công nợ' => $this->money($s->debt_balance),
                    ])),
            ));
        }

        if ($user->can('sales.view')) {
            $results = $results->concat($this->search(
                Sale::query()->with(['customer:id,full_name,phone', 'items.product:id,name,sku']),
                $tokens, ['code'],
                ['customer' => ['full_name', 'phone'], 'items.product' => ['name', 'sku', 'search_text']], $this->limitFor('Hóa đơn'),
                fn (Sale $s) => [$s->code, $s->customer?->full_name, $s->customer?->phone,
                    ...$s->items->map(fn ($item) => $item->product?->name)->all()],
                fn (Sale $s) => $this->result('Hóa đơn', 'sale', $s->id, $s->code,
                    $this->summary(
                        $s->customer?->full_name ? 'Khách: ' . $s->customer->full_name : 'Khách lẻ',
                        $this->money($s->grand_total),
                        $this->matchedItems($s->items->map(fn ($item) => $item->product?->name)->all(), $tokens),
                    ),
                    route('sales.index', ['open_sale' => $s->id], false), [],
                    $s->status === 'cancelled' ? $this->badge('Đã hủy', 'red') : null,
                    fields: $this->fields([
                        'Khách hàng' => $s->customer?->full_name ?: 'Khách lẻ',
                        'Số điện thoại' => $s->customer?->phone,
                        'Ngày bán' => $s->created_at?->format('d/m/Y H:i'),
                        'Tổng tiền' => $this->money($s->grand_total),
                        'Đã trả' => $this->money($s->paid_amount),
                        'Còn nợ' => $this->money(max(0, $s->grand_total - $s->paid_amount)),
                    ]),
                    items: $s->items->map(fn ($item) => ($item->product?->name ?: 'Sản phẩm') . ' × ' . (float) $item->quantity)->all()),
                true,
            ));
        }

        if ($user->can('stock_imports.view')) {
            $results = $results->concat($this->search(
                StockImport::query()->with('supplier:id,name'),
                $tokens, ['code', 'party_name', 'party_phone'], ['supplier' => ['name', 'phone']], $this->limitFor('Phiếu nhập'),
                fn (StockImport $i) => [$i->code, $i->supplier?->name, $i->supplier?->phone, $i->party_name, $i->party_phone],
                fn (StockImport $i) => $this->result('Phiếu nhập', 'stock-import', $i->id, $i->code,
                    $this->summary($i->supplier?->name ?: $i->party_name, $this->money($i->grand_total), $i->import_date?->format('d/m/Y')),
                    route('stock.index', ['open_import' => $i->id], false), [],
                    match ($i->status) {
                        'draft' => $this->badge('Nháp', 'slate'),
                        'cancelled' => $this->badge('Đã hủy', 'red'),
                        'pending' => $this->badge('Chờ xử lý', 'amber'),
                        default => null,
                    },
                    fields: $this->fields([
                        'Đối tác' => $i->supplier?->name ?: $i->party_name,
                        'Số điện thoại' => $i->supplier?->phone ?: $i->party_phone,
                        'Ngày nhập' => $this->date($i->import_date),
                        'Tổng tiền' => $this->money($i->grand_total),
                        'Đã trả' => $this->money($i->paid_amount),
                        'Ghi chú' => $i->note,
                    ])),
                true,
            ));
        }

        if ($user->can('repairs.view')) {
            $results = $results->concat($this->search(
                Repair::query()->with(['customer:id,full_name,phone', 'parts:id,repair_id,product_name,quantity']),
                $tokens,
                ['code', 'contact_phone', 'device_name', 'model', 'imei', 'serial', 'repair_request'],
                ['customer' => ['full_name', 'phone'], 'parts' => ['product_name', 'sku']], $this->limitFor('Phiếu sửa chữa'),
                fn (Repair $r) => [$r->code, $r->customer?->full_name, $r->contact_phone, $r->customer?->phone,
                    $r->device_name, $r->model, $r->imei, $r->serial, $r->repair_request,
                    ...$r->parts->pluck('product_name')->all()],
                fn (Repair $r) => $this->result('Phiếu sửa chữa', 'repair', $r->id, $r->code ?: $r->device_name,
                    $this->summary(
                        $r->device_name,
                        $r->customer?->full_name,
                        $r->contact_phone ?: $r->customer?->phone,
                        $this->matchedItems($r->parts->pluck('product_name')->all(), $tokens, 'Linh kiện'),
                    ),
                    route('repairs.index', ['open_repair' => $r->id], false), [],
                    match ($r->status) {
                        'pending' => $this->badge('Chờ sửa', 'amber'),
                        'repairing' => $this->badge('Đang sửa', 'blue'),
                        'completed' => $this->badge('Sửa xong', 'green'),
                        'returned', 'delivered' => $this->badge('Đã trả máy', 'slate'),
                        'cancelled' => $this->badge('Đã hủy', 'red'),
                        default => null,
                    },
                    fields: $this->fields([
                        'Thiết bị' => $r->device_name,
                        'IMEI / Serial' => $r->imei ?: $r->serial,
                        'Khách hàng' => $r->customer?->full_name,
                        'Số điện thoại' => $r->contact_phone ?: $r->customer?->phone,
                        'Yêu cầu sửa' => $r->repair_request,
                        'Ngày nhận' => $this->date($r->received_at),
                        'Giá dự kiến' => (float) $r->estimated_cost > 0 ? $this->money($r->estimated_cost) : null,
                        'Thành tiền' => (float) $r->final_cost > 0 ? $this->money($r->final_cost) : null,
                    ]),
                    items: $r->parts->map(fn ($part) => $part->product_name . ' × ' . (float) $part->quantity)->all()),
                true,
            ));
        }

        if ($user->can('categories.view')) {
            $results = $results->concat($this->search(
                Category::query(), $tokens, ['name'], [], $this->limitFor('Danh mục'),
                fn (Category $c) => [$c->name],
                fn (Category $c) => $this->result('Danh mục', 'category', $c->id, $c->name, 'Danh mục sản phẩm',
                    route('categories.index', ['open_category' => $c->id], false),
                    fields: $this->fields([
                        'Loại' => 'Danh mục sản phẩm',
                    ])),
            ));
        }

        if ($user->can('brands.view')) {
            $results = $results->concat($this->search(
                Brand::query()->with('categories:id,name'), $tokens, ['name'], [], $this->limitFor('Thương hiệu'),
                fn (Brand $b) => [$b->name],
                fn (Brand $b) => $this->result('Thương hiệu', 'brand', $b->id, $b->name,
                    $b->categories->pluck('name')->join(', ') ?: null,
                    route('brands.index', ['open_brand' => $b->id], false),
                    fields: $this->fields([
                        'Danh mục' => $b->categories->pluck('name')->join(', '),
                    ])),
            ));
        }

        if ($user->can('settings.view')) {
            $results = $results->concat($this->search(
                Unit::query(), $tokens, ['name', 'short_name'], [], $this->limitFor('Đơn vị tính'),
                fn (Unit $u) => [$u->name, $u->short_name],
                fn (Unit $u) => $this->result('Đơn vị tính', 'unit', $u->id, $u->name, $u->short_name,
                    route('units.index', ['open_unit' => $u->id], false),
                    fields: $this->fields([
                        'Tên viết tắt' => $u->short_name,
                    ])),
            ));
        }

        if ($user->can('users.view')) {
            $results = $results->concat($this->search(
                User::query(), $tokens, ['name', 'email'], [], $this->limitFor('Nhân viên'),
                fn (User $u) => [$u->name, $u->email],
                fn (User $u) => $this->result('Nhân viên', 'user', $u->id, $u->name, $u->email,
                    route('users.index', ['open_user' => $u->id], false),
                    fields: $this->fields([
                        'Email' => $u->email,
                        'Tên đăng nhập' => $u->username,
                        'Số điện thoại' => $u->phone,
                    ])),
            ));
        }

        return response()->json([
            'results' => $results->values(),
            'more' => array_values(array_unique($this->more)),
            'search_url' => $this->canLookup ? route('product-imeis.lookup', ['q' => $term], false) : null,
        ]);
    }

    /**
     * Bước 1: mọi từ khóa đều phải xuất hiện (không phân biệt dấu/hoa thường, không cần đúng thứ tự).
     * Bước 2 (chỉ khi bước 1 không có kết quả): lấy ứng viên theo mẩu 3 ký tự rồi chấm điểm gần đúng, cho phép gõ sai nhẹ.
     *
     * @param  array<int, string>  $columns
     * @param  array<string, array<int, string>>  $relations  quan hệ => cột
     */
    private function search($query, array $tokens, array $columns, array $relations, int $limit,
        callable $haystack, callable $map, bool $latest = false)
    {
        $order = fn ($q) => $latest ? $q->latest('id') : $q;
        $matchPiece = function ($q, string $piece) use ($columns, $relations) {
            // "d" cũng phải khớp "đ" vì collation không coi hai chữ này là một
            $variants = array_unique([$piece, str_replace('d', 'đ', $piece)]);
            $likes = array_map(fn ($v) => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v) . '%', $variants);
            $q->where(function ($inner) use ($columns, $relations, $likes) {
                foreach ($likes as $like) {
                    foreach ($columns as $column) {
                        $inner->orWhere($column, 'like', $like);
                    }
                    foreach ($relations as $relation => $relationColumns) {
                        $inner->orWhereHas($relation, function ($related) use ($relationColumns, $like) {
                            $related->where(function ($r) use ($relationColumns, $like) {
                                foreach ($relationColumns as $column) {
                                    $r->orWhere($column, 'like', $like);
                                }
                            });
                        });
                    }
                }
            });
        };

        $exact = $order(clone $query)
            ->where(function ($q) use ($tokens, $matchPiece) {
                foreach ($tokens as $token) {
                    $matchPiece($q, $token);
                }
            })
            ->limit(max(60, ($limit + 1) * 5))->get();

        // Lấy dư ứng viên rồi xếp theo độ chính xác để kết quả sát nhất luôn nằm trên cùng.
        if ($exact->count() > 1) {
            $exact = FuzzyMatcher::rank($exact, $this->term, fn ($model) => array_values($haystack($model)));
        }

        $models = $exact;
        // Đã có kết quả khớp chính xác thì không thêm kết quả "gần đúng" (tránh thừa kết quả khi gõ nguyên mã); chỉ gợi ý khi không khớp gì.
        if ($exact->isEmpty()) {
            $candidates = $order(clone $query)
                ->where(function ($q) use ($tokens, $matchPiece) {
                    foreach (FuzzyMatcher::fragments($tokens) as $fragment) {
                        $q->orWhere(fn ($piece) => $matchPiece($piece, $fragment));
                    }
                })
                ->whereNotIn('id', $exact->pluck('id'))
                ->limit(150)->get();

            $fuzzy = $candidates
                ->map(fn ($model) => [$model, FuzzyMatcher::score($tokens, collect($haystack($model))->filter()->join(' '))])
                ->filter(fn ($pair) => $pair[1] !== null)
                ->sortBy(fn ($pair) => $pair[1])
                ->map(fn ($pair) => $pair[0])
                ->take($limit + 1 - $exact->count());

            $models = $exact->concat($fuzzy);
        }

        $hasMore = $models->count() > $limit;
        $mapped = $models->take($limit)->map(function ($model) use ($map): array {
            $row = $map($model);
            $row['match'] = $this->matchFor($row);

            return $row;
        })->values();
        if ($hasMore && $mapped->isNotEmpty()) {
            $this->more[] = $mapped->first()['type'];
        }

        return $mapped;
    }

    /**
     * Trường khớp từ khóa (ngoài tiêu đề) cùng đoạn trích nội dung khớp, để dòng kết quả cho thấy vì sao tìm ra.
     *
     * @return array{field: string, snippet: string}|null
     */
    private function matchFor(array $row): ?array
    {
        $pairs = [['Tên', $row['label'] ?? ''], ['Chi tiết', $row['detail'] ?? '']];
        foreach ($row['fields'] ?? [] as $field) {
            $pairs[] = [$field['label'] ?? '', $field['value'] ?? ''];
        }
        $relevance = FuzzyMatcher::relevance($this->term, $pairs);
        if ($relevance === null || $relevance['field'] === 'Tên') {
            return null;
        }

        return ['field' => $relevance['field'], 'snippet' => $relevance['snippet']];
    }

    /** Tên sản phẩm/linh kiện khớp từ khóa, để hiện trong dòng kết quả. */
    private function matchedItems(array $names, array $tokens, string $label = 'Có'): ?string
    {
        $hits = collect($names)->filter()->unique()
            ->filter(fn ($name) => FuzzyMatcher::score($tokens, $name) !== null)
            ->take(2)->values();

        return $hits->isEmpty() ? null : $label . ': ' . $hits->join(', ');
    }

    /** Bỏ các dòng trống để modal tóm tắt chỉ hiện thông tin có dữ liệu. */
    private function fields(array $rows): array
    {
        return collect($rows)
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->map(fn ($value, $label) => ['label' => $label, 'value' => (string) $value])
            ->values()->all();
    }

    private function date($value): ?string
    {
        return $value ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y') : null;
    }

    private function money($value): string
    {
        return number_format((float) $value, 0, ',', '.') . ' đ';
    }

    private function badge(string $text, string $tone): array
    {
        return ['text' => $text, 'tone' => $tone];
    }

    private function summary(?string ...$parts): string
    {
        return collect($parts)->filter()->join(' · ');
    }

    private function result(string $type, string $recordType, int $recordId, ?string $label, ?string $detail, string $url, array $meta = [], ?array $badge = null, array $fields = [], array $items = []): array
    {
        // Có quyền Tra cứu thì mở thẳng hồ sơ trên trang Tra cứu; nếu không thì mở ở trang danh sách.
        $lookup = match ($recordType) {
            'product', 'customer', 'supplier', 'sale', 'user', 'imei' => ['type' => $recordType, 'id' => $recordId],
            'stock-import' => ['type' => 'import', 'id' => $recordId],
            'repair' => ['repair_id' => $recordId],
            default => null,
        };
        if ($this->canLookup && $lookup) {
            $url = route('product-imeis.lookup', ['q' => $this->term] + $lookup, false);
        }

        return [
            'type' => $type,
            'record' => ['type' => $recordType, 'id' => $recordId] + $meta,
            'label' => $label ?: $type,
            'detail' => $detail ?: '',
            'badge' => $badge,
            'fields' => $fields,
            'items' => $items,
            'url' => $url,
        ];
    }
}
