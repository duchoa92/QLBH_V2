<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Support\FuzzyMatcher;
use App\Support\SearchRanking;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use App\Services\CustomerImageService;
use App\Services\CustomerPhotoService;
use App\Models\CustomerImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    /*
    |--------------------------------------------------
    | INDEX
    |--------------------------------------------------
    */
    public function index(Request $request): Response
    {
        $search = (string) $request->get('search', '');
        $debt = in_array($request->query('debt'), ['owing', 'clear'], true) ? $request->query('debt') : '';
        $status = in_array($request->query('status'), ['active', 'blocked'], true) ? $request->query('status') : '';
        $points = in_array($request->query('points'), ['has', 'none'], true) ? $request->query('points') : '';
        $dateFrom = $this->validDate($request->query('date_from'));
        $dateTo = $this->validDate($request->query('date_to'));
        $perPage = in_array((int) $request->query('per_page', 20), [10, 20, 50, 100], true)
            ? (int) $request->query('per_page', 20) : 20;
        $sortBy = in_array($request->query('sort_by'), ['code', 'full_name', 'phone', 'point_balance', 'debt_balance', 'customer_type'], true)
            ? $request->query('sort_by') : 'created_at';
        $sortOrder = $request->query('sort_order') === 'asc' ? 'asc' : 'desc';

        $customers = Customer::query()
            ->select([
                'id',
                'code',
                'full_name',
                'nickname',
                'phone',
                'birthday',
                'gender',
                'cccd',
                'province',
                'district',
                'ward',
                'address',
                'note',
                'point_balance',
                'debt_balance',
                'customer_type',
                'is_active',
                'created_at',
            ])
            ->when($search, function ($query) use ($search) {
                $query->where(function ($match) use ($search): void {
                    FuzzyMatcher::applyTokens($match, $search, ['full_name', 'search_text', 'phone', 'cccd', 'code', 'email', 'address']);
                });
            })
            ->when($debt === 'owing', fn ($query) => $query->where('debt_balance', '>', 0))
            ->when($debt === 'clear', fn ($query) => $query->where(
                fn ($sub) => $sub->whereNull('debt_balance')->orWhere('debt_balance', '<=', 0)
            ))
            ->when($status === 'active', fn ($query) => $query->where(
                fn ($sub) => $sub->where('is_active', true)->orWhereNull('is_active')
            ))
            ->when($status === 'blocked', fn ($query) => $query->where('is_active', false))
            ->when($points === 'has', fn ($query) => $query->where('point_balance', '>', 0))
            ->when($points === 'none', fn ($query) => $query->where(
                fn ($sub) => $sub->whereNull('point_balance')->orWhere('point_balance', '<=', 0)
            ))
            ->when($dateFrom !== '', fn ($query) => $query->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($query) => $query->whereDate('created_at', '<=', $dateTo))
            ->withCount(['sales', 'repairs', 'debts', 'points'])
            ->with('primaryImage')
            ->orderBy($sortBy, $sortOrder)
            ->paginate($perPage)
            ->withQueryString();

        $photos = app(CustomerPhotoService::class);
        $customers->through(function (Customer $customer) use ($photos) {
            $customer->setAttribute('avatar_url', $customer->primaryImage ? $photos->url($customer, $customer->primaryImage) : null);
            $customer->unsetRelation('primaryImage');

            $customer->setAttribute('has_transactions',
                ($customer->sales_count + $customer->repairs_count + $customer->debts_count + $customer->points_count) > 0
                || abs((float) $customer->debt_balance) > 0
                || abs((float) $customer->point_balance) > 0
            );

            return $customer;
        });

        return Inertia::render('Customers/Index', [
            'customers' => $customers,
            'filters' => [
                'search' => $search,
                'debt' => $debt,
                'status' => $status,
                'points' => $points,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'sort_by' => $sortBy,
                'sort_order' => $sortOrder,
                'per_page' => $perPage,
            ],
        ]);
    }

    /** Chỉ nhận ngày dạng YYYY-MM-DD, giá trị lạ bị bỏ qua thay vì gây lỗi 500. */
    private function validDate(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }

    /*
    |--------------------------------------------------
    | STORE
    |--------------------------------------------------
    */
    public function store(Request $request)
    {
        $request->merge(['cccd' => Customer::normalizeCccd($request->input('cccd'))]);
        $data = $request->validate([

            'full_name' => ['required', 'string', 'max:255'],

            'nickname' => ['nullable', 'string', 'max:100'],

            'phone' => ['nullable', 'string', 'max:20'],

            'birthday' => ['nullable', 'date'],

            'gender' => ['nullable', 'string'],

            'cccd' => ['nullable', 'string', 'regex:/^\\d{9,12}$/', Rule::unique('customers', 'cccd')],

            'province' => ['nullable', 'string'],

            'district' => ['nullable', 'string'],

            'ward' => ['nullable', 'string'],

            'address' => ['nullable', 'string'],

            'note' => ['nullable', 'string'],

            /*
            |--------------------------------------------------
            | IMAGES
            |--------------------------------------------------
            */
            'images.*' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],

            ...CustomerPhotoService::rules(),

        ], [
            'cccd.regex' => 'CCCD phải gồm 9 hoặc 12 chữ số.',
            'cccd.unique' => 'Số CCCD này đã tồn tại trong hệ thống.',
        ]);

        /*
        |--------------------------------------------------
        | Tạo khách hàng
        |--------------------------------------------------
        */
        $customer = Customer::create([

            ...collect($data)->except(CustomerPhotoService::inputKeys())->all(),

            'code' => 'KH' . str_pad(
                (string) (Customer::max('id') + 1),
                6,
                '0',
                STR_PAD_LEFT
            ),

            'customer_type' => 'retail',

            'is_active' => true,
        ]);

        /*
        |--------------------------------------------------
        | UPLOAD IMAGES
        |--------------------------------------------------
        */
        if ($request->hasFile('images')) {

            $imageService = app(CustomerImageService::class);

            foreach ($request->file('images') as $index => $image) {

                $imageService->upload(
                    customer: $customer,
                    file: $image,
                    isPrimary: $index === 0
                );
            }
        }

        app(CustomerPhotoService::class)->sync($customer, $request);

        return back()
            ->with('success', 'Tạo khách hàng thành công');
    }

    /*
    |--------------------------------------------------
    | Khách hàng
    |--------------------------------------------------
    */



    // Cập nhật khách hàng
    public function update(Request $request, Customer $customer)
    {
        $request->merge(['cccd' => Customer::normalizeCccd($request->input('cccd'))]);
        $data = $request->validate([
            'full_name' => ['required', 'string'],
            'nickname' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string'],
            'birthday' => ['nullable', 'date'],
            'gender' => ['nullable', 'string'],
            'cccd' => ['nullable', 'string', 'regex:/^\\d{9,12}$/', Rule::unique('customers', 'cccd')->ignore($customer->id)],
            'province' => ['nullable', 'string'],
            'district' => ['nullable', 'string'],
            'ward' => ['nullable', 'string'],
            'address' => ['nullable', 'string'],
            'note' => ['nullable', 'string'],
            ...CustomerPhotoService::rules(),
        ], [
            'cccd.regex' => 'CCCD phải gồm 9 hoặc 12 chữ số.',
            'cccd.unique' => 'Số CCCD này đã tồn tại trong hệ thống.',
        ]);

        $customer->update(collect($data)->except(CustomerPhotoService::inputKeys())->all());
        app(CustomerPhotoService::class)->sync($customer, $request);

        return back()
            ->with('success', 'Cập nhật khách hàng thành công');
    }

    // Xóa khách hàng: chỉ cho xóa khi chưa có bất kỳ phát sinh nào
    public function destroy(Customer $customer)
    {
        $usage = $customer->usageSummary();

        if ($usage['total'] > 0) {
            $parts = array_filter([
                $usage['sales'] ? "{$usage['sales']} hóa đơn" : null,
                $usage['repairs'] ? "{$usage['repairs']} phiếu sửa chữa" : null,
                $usage['debts'] ? "{$usage['debts']} giao dịch công nợ" : null,
                $usage['points'] ? "{$usage['points']} giao dịch điểm" : null,
            ]);
            $detail = $parts ? ' (' . implode(', ', $parts) . ')' : ' (còn số dư công nợ/điểm)';

            throw ValidationException::withMessages([
                'customer' => "Khách hàng {$customer->full_name} đã có phát sinh{$detail} nên không thể xóa. Hãy dùng chức năng Chặn để ngừng giao dịch.",
            ]);
        }

        DB::transaction(function () use ($customer) {
            // Giải phóng SĐT/CCCD (có ràng buộc duy nhất) để có thể tạo lại khách sau này.
            $customer->forceFill(['phone' => null, 'cccd' => null, 'is_active' => false])->save();
            $customer->delete();
        });

        // Không giữ ảnh mặt / CCCD của khách đã xóa.
        app(CustomerPhotoService::class)->deleteAll($customer);

        return back()->with('success', 'Đã xóa khách hàng');
    }

    // Chặn / bỏ chặn khách hàng (không cho phát sinh giao dịch mới)
    public function toggleBlock(Customer $customer)
    {
        $block = ! $customer->isBlocked();
        $customer->update(['is_active' => ! $block]);

        return back()->with('success', $block ? 'Đã chặn khách hàng' : 'Đã bỏ chặn khách hàng');
    }


    /** Đường dẫn ảnh của khách (dùng cho form sửa). */
    public function photos(Customer $customer)
    {
        return response()->json(app(CustomerPhotoService::class)->urls($customer->load('images')));
    }

    public function photo(Customer $customer, CustomerImage $image)
    {
        abort_unless((int) $image->customer_id === (int) $customer->id, 404);
        $disk = Storage::disk('local')->exists($image->path) ? Storage::disk('local') : Storage::disk('public');
        abort_unless($disk->exists($image->path), 404);

        return $disk->response($image->path, null, [
            'Cache-Control' => 'private, no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // Tìm kiếm khách hàng (API)
    public function search(Request $request)
    {
        $search = (string) $request->get('search', '');

        $customers = Customer::query()

            ->select([
                'id',
                'code',
                'full_name',
                'nickname',
                'phone',
                'cccd',
            ])

            ->withSum([
                'sales as debt_balance' => function ($query) {
                    $query->where('status', 'unpaid');
                },
            ], 'remaining_amount')

            ->withSum([
                'sales as total_debt' => function ($query) {
                    $query->where('status', 'unpaid');
                }
            ], 'remaining_amount')

            ->where(function ($q) use ($search): void {
                FuzzyMatcher::applyTokens($q, $search, ['full_name', 'search_text', 'phone', 'cccd', 'code']);
            })

            ->notBlocked()

            ->limit(40)

            ->get();

        $customers = SearchRanking::customers($customers, trim((string) $search), 10);

        return response()->json($customers);
    }

}
