<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerPoint;
use App\Models\GiftRedemption;
use App\Models\PortalDevice;
use App\Models\PortalRegistration;
use App\Models\Promotion;
use App\Models\RewardGift;
use App\Services\FaceImageStorage;
use App\Services\Portal\GiftRedemptionService;
use App\Services\Portal\PortalFaceService;
use App\Support\FaceMatcher;
use App\Support\PortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Cổng khách hàng công khai (/khach): đăng ký, đăng nhập bằng PIN hoặc khuôn mặt, tra điểm, giữ quà. */
class PortalController extends Controller
{
    public function __construct(private PortalFaceService $faces, private GiftRedemptionService $gifts)
    {
    }

    public function page(Request $request)
    {
        return response()->view('portal.app', [
            'shopName' => (string) (setting('store_name') ?: setting('shop_name') ?: config('app.name')),
            'disabled' => $this->disabledMessage($request),
            'config' => [
                'faceEnabled' => $this->faces->enabled(),
                'holdDays' => PortalAccess::holdDays(),
                'channel' => PortalAccess::channel($request),
            ],
        ])->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function state(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request, false)) {
            return $blocked;
        }

        return $this->stateResponse($request);
    }

    /**
     * Ghi nhận thiết bị khi khách mở trang. Chỉ lấy thông tin kỹ thuật không nhạy cảm (loại máy, trình duyệt,
     * ngôn ngữ, múi giờ, kích thước màn hình); không lấy vị trí, danh bạ hay dữ liệu cá nhân khác.
     */
    public function ping(Request $request): JsonResponse
    {
        if ($this->disabledMessage($request)) {
            return response()->json(['ok' => false]);
        }
        $data = $request->validate([
            'device_id' => ['required', 'regex:/^[a-f0-9]{16,40}$/'],
            'info' => ['nullable', 'array'],
        ]);
        $info = [];
        foreach (['lang', 'langs', 'tz', 'screen', 'viewport', 'dpr', 'touch', 'platform', 'mobile', 'conn', 'dark', 'standalone'] as $key) {
            $value = $data['info'][$key] ?? null;
            if (is_scalar($value) && $value !== '') {
                $info[$key] = mb_substr((string) $value, 0, 80);
            }
        }
        $customerId = PortalAccess::customerId($request);
        $now = now();
        $device = PortalDevice::query()->where('device_id', $data['device_id'])->first();
        $newVisit = ! $request->session()->get('portal.visit_logged');
        $attributes = [
            'channel' => PortalAccess::channel($request),
            'ip' => mb_substr((string) $request->ip(), 0, 45),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'info' => $info ?: null,
            'last_seen_at' => $now,
        ];
        if ($customerId) {
            $attributes['customer_id'] = $customerId;
        }
        if ($device) {
            $device->update($attributes + ($newVisit ? ['visits' => $device->visits + 1] : []));
        } else {
            PortalDevice::query()->create($attributes + ['device_id' => $data['device_id'], 'visits' => 1, 'first_seen_at' => $now]);
        }
        if ($newVisit) {
            $request->session()->put('portal.visit_logged', true);
            PortalAccess::log($request, 'visit', 'ok', $customerId);
        }

        return response()->json(['ok' => true]);
    }

    public function login(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'pin' => ['required', 'regex:/^\d{4,6}$/'],
        ], ['pin.regex' => 'Mã PIN gồm 4 đến 6 chữ số.']);

        $variants = PortalAccess::phoneVariants($data['phone']);
        $customer = null;
        if ($variants !== []) {
            $marks = implode(',', array_fill(0, count($variants), '?'));
            $customer = Customer::query()->where('is_active', true)
                ->whereRaw("REPLACE(REPLACE(REPLACE(phone,' ',''),'.',''),'-','') IN ($marks)", $variants)
                ->first();
        }
        $fail = 'Số điện thoại hoặc mã PIN không đúng.';

        if ($customer && $customer->portal_locked_until && $customer->portal_locked_until > now()) {
            PortalAccess::log($request, 'login_pin', 'fail', $customer->id, ['reason' => 'locked']);

            return response()->json(['message' => 'Tài khoản tạm khóa do nhập sai nhiều lần. Vui lòng thử lại sau ít phút.'], 429);
        }
        $hash = $customer?->portal_pin_hash;
        // Luôn tốn một lần băm để thời gian phản hồi không lộ số điện thoại nào có tài khoản.
        $valid = $hash ? Hash::check($data['pin'], $hash) : (strlen(Hash::make($data['pin'])) < 0);
        if (! $customer || ! $hash || ! $valid) {
            if ($customer) {
                $attempts = (int) $customer->portal_failed_attempts + 1;
                $lock = $attempts >= PortalAccess::MAX_FAILURES;
                Customer::query()->whereKey($customer->id)->update([
                    'portal_failed_attempts' => $lock ? 0 : $attempts,
                    'portal_locked_until' => $lock ? now()->addMinutes(PortalAccess::LOCK_MINUTES) : null,
                ]);
            }
            PortalAccess::log($request, 'login_pin', 'fail', $customer?->id);

            return response()->json(['message' => $fail], 422);
        }

        Customer::query()->whereKey($customer->id)->update(['portal_failed_attempts' => 0, 'portal_locked_until' => null]);
        PortalAccess::login($request, (int) $customer->id, 'pin');
        PortalAccess::log($request, 'login_pin', 'ok', $customer->id);

        return $this->stateResponse($request);
    }

    public function faceLogin(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        if (! $this->faces->enabled()) {
            return response()->json(['message' => 'Đăng nhập bằng khuôn mặt hiện đang tắt. Hãy dùng số điện thoại và mã PIN.'], 403);
        }
        $data = $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:3'],
            'images.*' => ['required', 'string', 'max:3145728', 'starts_with:data:image/'],
        ]);

        try {
            $probes = $this->faces->descriptors($data['images']);
        } catch (RuntimeException $error) {
            PortalAccess::log($request, 'login_face', 'fail', null, ['reason' => 'no_face']);

            return response()->json(['message' => $error->getMessage()], 422);
        }
        $match = $this->faces->identify($probes);
        if ($match === []) {
            PortalAccess::log($request, 'login_face', 'fail', null, ['reason' => 'no_match']);

            return response()->json(['message' => 'Chưa nhận ra bạn. Hãy thử lại hoặc đăng nhập bằng số điện thoại và mã PIN.'], 422);
        }

        PortalAccess::login($request, $match['customer_id'], 'face');
        PortalAccess::log($request, 'login_face', 'ok', $match['customer_id'], ['score' => $match['best']]);

        return $this->stateResponse($request);
    }

    public function logout(Request $request): JsonResponse
    {
        PortalAccess::logout($request);

        return response()->json(['authenticated' => false]);
    }

    public function register(Request $request, FaceImageStorage $faceImages): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $data = $request->validate([
            'full_name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'max:20'],
            'birthday' => ['nullable', 'date', 'before:today', 'after:1900-01-01'],
            'pin' => ['required', 'regex:/^\d{4,6}$/'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*' => ['required', 'string', 'max:3145728', 'starts_with:data:image/'],
            'consent' => ['nullable', 'boolean'],
        ], ['pin.regex' => 'Mã PIN gồm 4 đến 6 chữ số.']);

        $variants = PortalAccess::phoneVariants($data['phone']);
        if ($variants === []) {
            return response()->json(['message' => 'Số điện thoại không hợp lệ.'], 422);
        }
        $phone = $variants[0];
        $images = array_values($data['images'] ?? []);
        if ($images !== [] && ! $request->boolean('consent')) {
            return response()->json(['message' => 'Cần đồng ý cho cửa hàng lưu đặc trưng khuôn mặt để dùng tính năng quét mặt.'], 422);
        }
        if ($images !== [] && ! $this->faces->enabled()) {
            return response()->json(['message' => 'Tính năng quét khuôn mặt hiện đang tắt. Bạn có thể đăng ký chỉ bằng số điện thoại.'], 422);
        }
        if (PortalRegistration::query()->where('status', 'pending')->whereIn('phone', $variants)->exists()) {
            return response()->json(['message' => 'Số điện thoại này đã gửi đăng ký và đang chờ cửa hàng duyệt.'], 422);
        }
        if (PortalRegistration::query()->where('ip', (string) $request->ip())->where('status', 'pending')->where('created_at', '>=', now()->subDay())->count() >= 5) {
            return response()->json(['message' => 'Thiết bị này đã gửi quá nhiều đăng ký hôm nay. Vui lòng liên hệ cửa hàng.'], 429);
        }

        $descriptors = null;
        $matched = null;
        if ($images !== []) {
            try {
                $descriptors = $this->faces->descriptors($images);
            } catch (RuntimeException $error) {
                return response()->json(['message' => $error->getMessage()], 422);
            }
            if (count($descriptors) > 1 && count(FaceMatcher::coherentDescriptors($descriptors, FaceMatcher::SFACE)) < 2) {
                return response()->json(['message' => 'Các ảnh chưa giống nhau. Chỉ một người trong khung hình, nhìn thẳng camera rồi chụp lại.'], 422);
            }
            $matched = ($this->faces->identify($descriptors)['customer_id'] ?? null);
        }
        $existing = Customer::query()
            ->whereRaw("REPLACE(REPLACE(REPLACE(phone,' ',''),'.',''),'-','') IN (".implode(',', array_fill(0, count($variants), '?')).')', $variants)
            ->value('id');

        $paths = [];
        try {
            foreach ($images as $image) {
                $paths[] = $faceImages->storeDataUrl($image, 'portal-registrations');
            }
        } catch (\InvalidArgumentException $error) {
            $faceImages->deleteMany($paths);

            return response()->json(['message' => $error->getMessage()], 422);
        }

        $registration = PortalRegistration::query()->create([
            'full_name' => trim($data['full_name']),
            'phone' => $phone,
            'birthday' => $data['birthday'] ?? null,
            'pin_hash' => Hash::make($data['pin']),
            'descriptors' => $descriptors,
            'photo_paths' => $paths ?: null,
            'engine' => $descriptors ? FaceMatcher::SFACE : null,
            'consented_at' => $images !== [] ? now() : null,
            'status' => 'pending',
            'matched_customer_id' => $existing ?: $matched,
            'channel' => PortalAccess::channel($request),
            'ip' => mb_substr((string) $request->ip(), 0, 45),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);
        PortalAccess::log($request, 'register', 'ok', null, ['registration_id' => $registration->id, 'with_face' => $images !== []]);

        return response()->json(['submitted' => true, 'message' => 'Đã gửi đăng ký. Cửa hàng sẽ duyệt và bạn có thể đăng nhập sau khi được duyệt.']);
    }

    public function setPin(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $customer = $this->customer($request);
        if (! $customer) {
            return response()->json(['message' => 'Vui lòng đăng nhập.'], 401);
        }
        // Chỉ cho đặt PIN lần đầu (đăng nhập bằng khuôn mặt) hoặc đổi PIN khi đã đăng nhập bằng PIN.
        if ($customer->portal_pin_hash && $request->session()->get(PortalAccess::SESSION_VIA) !== 'pin') {
            return response()->json(['message' => 'Hãy đăng nhập bằng mã PIN hiện tại để đổi PIN.'], 403);
        }
        $data = $request->validate(['pin' => ['required', 'regex:/^\d{4,6}$/']], ['pin.regex' => 'Mã PIN gồm 4 đến 6 chữ số.']);
        Customer::query()->whereKey($customer->id)->update(['portal_pin_hash' => Hash::make($data['pin']), 'portal_failed_attempts' => 0, 'portal_locked_until' => null]);
        PortalAccess::log($request, 'set_pin', 'ok', $customer->id);

        return $this->stateResponse($request);
    }

    public function reserve(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $customer = $this->customer($request);
        if (! $customer) {
            return response()->json(['message' => 'Vui lòng đăng nhập.'], 401);
        }
        $data = $request->validate(['gift_id' => ['required', 'integer', Rule::exists('reward_gifts', 'id')]]);
        try {
            $redemption = $this->gifts->reserve($customer, RewardGift::query()->findOrFail($data['gift_id']), PortalAccess::channel($request));
        } catch (RuntimeException $error) {
            PortalAccess::log($request, 'reserve', 'fail', $customer->id, ['reason' => $error->getMessage()]);

            return response()->json(['message' => $error->getMessage()], 422);
        }
        PortalAccess::log($request, 'reserve', 'ok', $customer->id, ['code' => $redemption->code]);

        return $this->stateResponse($request, ['reserved_code' => $redemption->code]);
    }

    public function cancel(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $customer = $this->customer($request);
        if (! $customer) {
            return response()->json(['message' => 'Vui lòng đăng nhập.'], 401);
        }
        $data = $request->validate(['id' => ['required', 'integer']]);
        $redemption = GiftRedemption::query()->where('customer_id', $customer->id)->find($data['id']);
        if (! $redemption) {
            return response()->json(['message' => 'Không tìm thấy lượt giữ quà.'], 404);
        }
        try {
            $this->gifts->cancel($redemption, 'Khách tự hủy trên cổng khách hàng');
        } catch (RuntimeException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }
        PortalAccess::log($request, 'cancel', 'ok', $customer->id, ['code' => $redemption->code]);

        return $this->stateResponse($request);
    }

    private function disabledMessage(Request $request): ?string
    {
        if (! PortalAccess::enabled()) {
            return 'Cổng khách hàng đang tạm đóng. Vui lòng liên hệ cửa hàng.';
        }
        if (PortalAccess::channel($request) === 'remote' && ! PortalAccess::remoteEnabled()) {
            return 'Cổng khách hàng hiện chỉ dùng được khi bạn ở cửa hàng. Vui lòng quay lại sau.';
        }

        return null;
    }

    /** Trả về lỗi nếu cổng đang đóng hoặc thiết bị đang bị tạm khóa. $checkLock=false cho thao tác chỉ đọc. */
    private function guard(Request $request, bool $checkLock = true): ?JsonResponse
    {
        if ($message = $this->disabledMessage($request)) {
            return response()->json(['message' => $message], 403);
        }
        if ($checkLock && PortalAccess::deviceLocked((string) $request->ip())) {
            return response()->json(['message' => 'Thiết bị này tạm bị khóa do thử sai nhiều lần. Vui lòng thử lại sau ít phút hoặc liên hệ cửa hàng.'], 429);
        }

        return null;
    }

    private function customer(Request $request): ?Customer
    {
        $id = PortalAccess::customerId($request);
        $customer = $id ? Customer::query()->where('is_active', true)->find($id) : null;
        if ($id && ! $customer) {
            PortalAccess::logout($request);
        }

        return $customer;
    }

    private function stateResponse(Request $request, array $extra = []): JsonResponse
    {
        $this->gifts->expireDue();
        $customer = $this->customer($request);
        $payload = ['authenticated' => (bool) $customer, 'customer' => null, 'gifts' => [], 'reservations' => [], 'history' => [], 'announcements' => $this->announcements()];

        if ($customer) {
            $reserved = $this->gifts->reservedPoints((int) $customer->id);
            $points = (int) floor((float) $customer->point_balance);
            $payload['customer'] = [
                'name' => $customer->full_name,
                'code' => $customer->code,
                'points' => $points,
                'reserved' => $reserved,
                'available' => max(0, $points - $reserved),
                'has_pin' => (bool) $customer->portal_pin_hash,
                'via' => $request->session()->get(PortalAccess::SESSION_VIA),
            ];
            $held = GiftRedemption::query()->where('status', 'reserved')->where('expires_at', '>', now())
                ->select('gift_id', DB::raw('count(*) as n'))->groupBy('gift_id')->pluck('n', 'gift_id');
            $payload['gifts'] = RewardGift::query()->available()->orderBy('points_cost')->get()->map(function (RewardGift $gift) use ($held): array {
                $left = $gift->stock === null ? null : max(0, (int) $gift->stock - (int) ($held[$gift->id] ?? 0));

                return [
                    'id' => $gift->id,
                    'name' => $gift->name,
                    'description' => $gift->description,
                    'points' => (int) $gift->points_cost,
                    'left' => $left,
                ];
            })->values();
            $payload['reservations'] = GiftRedemption::query()->with('gift:id,name')->where('customer_id', $customer->id)
                ->where(fn ($q) => $q->where('status', 'reserved')->where('expires_at', '>', now())
                    ->orWhere('updated_at', '>=', now()->subDays(30)))
                ->latest('id')->limit(15)->get()->map(fn (GiftRedemption $r): array => [
                    'id' => $r->id,
                    'code' => $r->code,
                    'gift' => $r->gift?->name,
                    'points' => $r->points,
                    'status' => ($r->status === 'reserved' && $r->expires_at->isPast()) ? 'expired' : $r->status,
                    'expires_at' => $r->expires_at->format('d/m/Y'),
                ])->values();
            $payload['history'] = CustomerPoint::query()->where('customer_id', $customer->id)->latest('id')->limit(6)->get()
                ->map(fn (CustomerPoint $p): array => [
                    'points' => $p->type === 'earn' ? (int) $p->points : -(int) $p->points,
                    'note' => (string) $p->note,
                    'date' => $p->created_at?->format('d/m'),
                ])->values();
        }

        // Mã phiên bản nội dung: trang khách gửi lại mã đã có, nếu không đổi thì chỉ trả về {unchanged:true} để cập nhật ngầm rất nhẹ.
        $rev = md5(json_encode($payload));
        if ($extra === [] && $request->query('rev') === $rev) {
            return response()->json(['unchanged' => true, 'rev' => $rev])->header('Cache-Control', 'no-store, private');
        }

        return response()->json($payload + $extra + ['rev' => $rev])->header('Cache-Control', 'no-store, private');
    }

    /** Chương trình đang chạy và được bật hiển thị cho khách. */
    private function announcements(): array
    {
        $days = ['0' => 'Chủ nhật', '1' => 'Thứ hai', '2' => 'Thứ ba', '3' => 'Thứ tư', '4' => 'Thứ năm', '5' => 'Thứ sáu', '6' => 'Thứ bảy'];

        return Promotion::query()->running()->where('show_on_portal', true)->orderByDesc('id')->limit(5)->get()
            ->map(function (Promotion $promotion) use ($days): array {
                $config = (array) $promotion->config;
                $text = trim((string) $promotion->description);
                if ($text === '') {
                    if ($promotion->type === 'multiplier') {
                        $factor = rtrim(rtrim(number_format((float) ($config['factor'] ?? 2), 1, '.', ''), '0'), '.');
                        $on = array_map(fn ($d) => $days[(string) $d] ?? '', (array) ($config['weekdays'] ?? []));
                        $text = 'Nhân '.$factor.' điểm khi mua hàng'.($on ? ' vào '.implode(', ', array_filter($on)) : '').'.';
                    } else {
                        $text = 'Đổi điểm lấy quà với ưu đãi đặc biệt.';
                    }
                }

                return [
                    'id' => $promotion->id,
                    'title' => $promotion->name,
                    'text' => $text,
                    'until' => $promotion->ends_at?->format('d/m/Y'),
                ];
            })->values()->all();
    }
}
