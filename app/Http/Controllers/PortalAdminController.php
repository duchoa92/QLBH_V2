<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerFaceProfile;
use App\Support\CustomerVisitIdentity;
use App\Models\CustomerFaceSample;
use App\Models\GiftRedemption;
use App\Models\PortalAccessLog;
use App\Models\PortalDevice;
use App\Models\PortalRegistration;
use App\Models\Promotion;
use App\Models\RewardGift;
use App\Models\Setting;
use App\Services\CustomerService;
use App\Services\FaceImageStorage;
use App\Services\Portal\GiftRedemptionService;
use App\Support\PortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Trang quản trị cổng khách hàng: duyệt đăng ký, quà khách đã giữ, quà tặng, khuyến mãi, giám sát truy cập. */
class PortalAdminController extends Controller
{
    public function __construct(private GiftRedemptionService $gifts, private FaceImageStorage $faceImages)
    {
    }

    public function index(Request $request): Response
    {
        // Mỗi nhóm dữ liệu là một hàm riêng: khi trang tự làm mới ngầm (partial reload) chỉ nhóm được yêu cầu mới được tính.
        return Inertia::render('Portal/Index', [
            'canManage' => (bool) $request->user()?->can('customers.edit'),
            'settings' => fn () => [
                'portal_enabled' => PortalAccess::enabled(),
                'portal_remote_enabled' => PortalAccess::remoteEnabled(),
                'portal_face_enabled' => filter_var(setting('portal_face_enabled', true), FILTER_VALIDATE_BOOLEAN),
                'portal_hold_days' => PortalAccess::holdDays(),
                'face_recognition_enabled' => filter_var(setting('face_recognition_enabled', false), FILTER_VALIDATE_BOOLEAN),
            ],
            'registrations' => fn () => $this->registrationsData(),
            'redemptions' => fn () => $this->redemptionsData(),
            'giftList' => fn () => RewardGift::query()->with('promotion:id,name')->orderByDesc('id')->get(),
            'promotions' => fn () => Promotion::query()->orderByDesc('id')->get(),
            'monitor' => fn () => $this->monitorData(),
        ]);
    }

    private function registrationsData(): array
    {
        return PortalRegistration::query()->latest('id')->limit(60)->get()->map(fn (PortalRegistration $r): array => [
            'id' => $r->id,
            'full_name' => $r->full_name,
            'phone' => $r->phone,
            'birthday' => $r->birthday?->format('d/m/Y'),
            'status' => $r->status,
            'reject_reason' => $r->reject_reason,
            'channel' => $r->channel,
            'ip' => $r->ip,
            'created_at' => $r->created_at?->format('d/m/Y H:i'),
            'photos' => count((array) $r->photo_paths),
            'matched' => $r->matched_customer_id ? Customer::withTrashed()->whereKey($r->matched_customer_id)->first(['id', 'code', 'full_name', 'phone']) : null,
        ])->values()->all();
    }

    private function redemptionsData(): array
    {
        $this->gifts->expireDue();

        return GiftRedemption::query()->with(['gift:id,name', 'customer:id,code,full_name'])->latest('id')->limit(80)->get()
            ->map(fn (GiftRedemption $r): array => [
                'id' => $r->id,
                'code' => $r->code,
                'customer' => $r->customer?->full_name,
                'customer_code' => $r->customer?->code,
                'customer_id' => $r->customer_id,
                'gift' => $r->gift?->name,
                'points' => $r->points,
                'status' => $r->status,
                'channel' => $r->channel,
                'reserved_at' => $r->reserved_at?->format('d/m H:i'),
                'expires_at' => $r->expires_at?->format('d/m/Y'),
                'verify_method' => $r->verify_method,
                'has_face' => CustomerFaceSample::query()->where('customer_id', $r->customer_id)->exists(),
            ])->values()->all();
    }

    private function monitorData(): array
    {
        $today = now()->startOfDay();
        $logsToday = PortalAccessLog::query()->where('created_at', '>=', $today);

        $hours = array_fill(0, 24, 0);
        foreach ((clone $logsToday)->get(['created_at']) as $row) {
            $hours[(int) $row->created_at->format('G')]++;
        }
        $faceOk = (clone $logsToday)->where('action', 'login_face')->where('result', 'ok')->count();
        $faceAll = (clone $logsToday)->where('action', 'login_face')->count();

        $lockedIps = PortalAccessLog::query()->where('result', 'fail')->where('created_at', '>=', now()->subMinutes(PortalAccess::LOCK_MINUTES))
            ->select('ip', DB::raw('count(*) as n'))->groupBy('ip')->having('n', '>=', PortalAccess::MAX_FAILURES)->pluck('n', 'ip')
            ->filter(fn ($n, $ip) => PortalAccess::deviceLocked((string) $ip))->map(fn ($n, $ip) => ['ip' => $ip, 'failures' => $n])->values();

        return [
            'visits_today' => (clone $logsToday)->where('action', 'visit')->count(),
            'remote_today' => (clone $logsToday)->where('action', 'visit')->where('channel', 'remote')->count(),
            'registrations_today' => (clone $logsToday)->where('action', 'register')->count(),
            'face_success_rate' => $faceAll > 0 ? (int) round($faceOk * 100 / $faceAll) : null,
            'reserve_today' => (clone $logsToday)->where('action', 'reserve')->where('result', 'ok')->count(),
            'hours' => $hours,
            'locked' => $lockedIps,
            'devices' => PortalDevice::query()->latest('last_seen_at')->limit(30)->get()->map(function (PortalDevice $d): array {
                $info = (array) $d->info;

                return [
                    'id' => $d->id,
                    'device' => $this->deviceLabel((string) $d->user_agent),
                    'channel' => $d->channel,
                    'ip' => $d->ip,
                    'visits' => $d->visits,
                    'screen' => $info['screen'] ?? null,
                    'lang' => $info['lang'] ?? null,
                    'tz' => $info['tz'] ?? null,
                    'conn' => $info['conn'] ?? null,
                    'customer' => $d->customer_id ? Customer::withTrashed()->whereKey($d->customer_id)->value('full_name') : null,
                    'first_seen' => $d->first_seen_at?->format('d/m/Y'),
                    'last_seen' => $d->last_seen_at?->format('d/m H:i'),
                ];
            })->values()->all(),
            'logs' => PortalAccessLog::query()->latest('id')->limit(60)->get()->map(fn (PortalAccessLog $l): array => [
                'time' => $l->created_at?->format('d/m H:i:s'),
                'channel' => $l->channel,
                'ip' => $l->ip,
                'device' => $this->deviceLabel((string) $l->user_agent),
                'action' => $l->action,
                'result' => $l->result,
                'customer' => $l->customer_id ? Customer::withTrashed()->whereKey($l->customer_id)->value('full_name') : null,
            ])->values()->all(),
        ];
    }

    public function photo(Request $request, PortalRegistration $registration, int $index)
    {
        $paths = array_values((array) $registration->photo_paths);
        abort_unless(isset($paths[$index]), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($paths[$index]), 404);

        return $disk->response($paths[$index], null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Ảnh mẫu khuôn mặt đã lưu của khách (để nhân viên đối chiếu khi khách đến nhận quà). */
    public function customerSamples(Customer $customer): JsonResponse
    {
        $ids = CustomerFaceSample::query()->where('customer_id', $customer->id)->orderBy('id')->limit(3)->pluck('id');

        return response()->json(['samples' => $ids->map(fn ($id) => route('api.customers.face-samples.show', ['customer' => $customer->id, 'sample' => $id]))->values()]);
    }

    public function approve(Request $request, PortalRegistration $registration, CustomerService $customers): JsonResponse
    {
        if ($registration->status !== 'pending') {
            return response()->json(['message' => 'Đăng ký này đã được xử lý.'], 422);
        }
        $data = $request->validate(['link_customer_id' => ['nullable', 'integer', 'exists:customers,id']]);

        $customer = DB::transaction(function () use ($registration, $data, $customers, $request): Customer {
            $customer = isset($data['link_customer_id'])
                ? Customer::query()->findOrFail($data['link_customer_id'])
                : $customers->create([
                    'full_name' => $registration->full_name,
                    'phone' => $registration->phone,
                    'birthday' => $registration->birthday?->toDateString(),
                    'note' => 'Tự đăng ký trên cổng khách hàng',
                ]);
            Customer::query()->whereKey($customer->id)->update(['portal_pin_hash' => $registration->pin_hash, 'portal_failed_attempts' => 0, 'portal_locked_until' => null]);

            $descriptors = (array) $registration->descriptors;
            if ($descriptors !== [] && $registration->engine) {
                CustomerVisitIdentity::clearRecognizedVisits($customer->id);
                CustomerFaceProfile::query()->where('customer_id', $customer->id)->where('engine', $registration->engine)->delete();
                foreach ($descriptors as $descriptor) {
                    CustomerFaceProfile::query()->create([
                        'customer_id' => $customer->id,
                        'descriptor' => array_map('floatval', $descriptor),
                        'engine' => $registration->engine,
                        'source' => 'enroll',
                        'consented_at' => $registration->consented_at ?? now(),
                        'consented_by' => $request->user()?->id,
                    ]);
                }
                $oldSamples = CustomerFaceSample::query()->where('customer_id', $customer->id)->get();
                $this->faceImages->deleteMany($oldSamples->pluck('image_path')->all());
                CustomerFaceSample::query()->where('customer_id', $customer->id)->delete();
                foreach ((array) $registration->photo_paths as $path) {
                    CustomerFaceSample::query()->create([
                        'customer_id' => $customer->id,
                        'image_path' => $path,
                        'source' => 'photo',
                        'consented_at' => $registration->consented_at ?? now(),
                        'consented_by' => $request->user()?->id,
                    ]);
                }
            }
            $registration->update([
                'status' => 'approved',
                'customer_id' => $customer->id,
                'reviewed_by' => $request->user()?->id,
                'reviewed_at' => now(),
                // Vector đã chuyển sang hồ sơ khách; không giữ bản sao thừa.
                'descriptors' => null,
            ]);

            return $customer;
        });

        return response()->json(['approved' => true, 'customer_id' => $customer->id]);
    }

    public function reject(Request $request, PortalRegistration $registration): JsonResponse
    {
        if ($registration->status !== 'pending') {
            return response()->json(['message' => 'Đăng ký này đã được xử lý.'], 422);
        }
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->faceImages->deleteMany((array) $registration->photo_paths);
        $registration->update([
            'status' => 'rejected',
            'reject_reason' => $data['reason'] ?? null,
            'reviewed_by' => $request->user()?->id,
            'reviewed_at' => now(),
            'descriptors' => null,
            'photo_paths' => null,
        ]);

        return response()->json(['rejected' => true]);
    }

    public function fulfil(Request $request, GiftRedemption $redemption): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:face,code_phone'],
            'phone_last4' => ['nullable', 'digits:4'],
        ]);
        if ($data['method'] === 'code_phone') {
            $phone = preg_replace('/\D+/', '', (string) Customer::withTrashed()->whereKey($redemption->customer_id)->value('phone'));
            if (! isset($data['phone_last4']) || $phone === '' || ! str_ends_with($phone, $data['phone_last4'])) {
                return response()->json(['message' => '4 số cuối điện thoại không khớp.'], 422);
            }
        }
        try {
            $this->gifts->fulfil($redemption, (int) $request->user()->id, $data['method']);
        } catch (RuntimeException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json(['fulfilled' => true]);
    }

    public function cancelRedemption(Request $request, GiftRedemption $redemption): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        try {
            $this->gifts->cancel($redemption, $data['reason'] ?? 'Nhân viên hủy');
        } catch (RuntimeException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json(['cancelled' => true]);
    }

    public function saveGift(Request $request, ?RewardGift $gift = null): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
            'points_cost' => ['required', 'integer', 'min:1', 'max:100000000'],
            'stock' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'is_active' => ['boolean'],
            'promotion_id' => ['nullable', 'integer', 'exists:promotions,id'],
        ]);
        $gift = $gift ? tap($gift)->update($data) : RewardGift::query()->create($data);

        return response()->json(['saved' => true, 'id' => $gift->id]);
    }

    public function deleteGift(RewardGift $gift): JsonResponse
    {
        if (GiftRedemption::query()->where('gift_id', $gift->id)->where('status', 'reserved')->exists()) {
            return response()->json(['message' => 'Quà này đang được khách giữ. Hãy tắt quà thay vì xóa.'], 422);
        }
        $gift->delete();

        return response()->json(['deleted' => true]);
    }

    public function savePromotion(Request $request, ?Promotion $promotion = null): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', 'in:multiplier,redeem'],
            'status' => ['required', 'in:draft,active,ended'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'factor' => ['nullable', 'numeric', 'min:1', 'max:10'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:0,6'],
            'description' => ['nullable', 'string', 'max:500'],
            'show_on_portal' => ['boolean'],
        ]);
        $payload = [
            'name' => $data['name'],
            'type' => $data['type'],
            'status' => $data['status'],
            'description' => $data['description'] ?? null,
            'show_on_portal' => (bool) ($data['show_on_portal'] ?? true),
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => isset($data['ends_at']) ? \Illuminate\Support\Carbon::parse($data['ends_at'])->endOfDay() : null,
            'config' => $data['type'] === 'multiplier' ? ['factor' => (float) ($data['factor'] ?? 2), 'weekdays' => array_values($data['weekdays'] ?? [])] : null,
        ];
        $promotion = $promotion ? tap($promotion)->update($payload) : Promotion::query()->create($payload);

        return response()->json(['saved' => true, 'id' => $promotion->id]);
    }

    public function deletePromotion(Promotion $promotion): JsonResponse
    {
        $promotion->delete();

        return response()->json(['deleted' => true]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'portal_enabled' => ['required', 'boolean'],
            'portal_remote_enabled' => ['required', 'boolean'],
            'portal_face_enabled' => ['required', 'boolean'],
            'portal_hold_days' => ['required', 'integer', 'min:1', 'max:60'],
        ]);
        foreach ($data as $key => $value) {
            Setting::set($key, is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        }

        return response()->json(['saved' => true]);
    }

    public function resetPin(Customer $customer): JsonResponse
    {
        Customer::query()->whereKey($customer->id)->update(['portal_pin_hash' => null, 'portal_failed_attempts' => 0, 'portal_locked_until' => null]);

        return response()->json(['reset' => true]);
    }

    public function unlockDevice(Request $request): JsonResponse
    {
        $data = $request->validate(['ip' => ['required', 'ip']]);
        PortalAccessLog::query()->create(['channel' => 'lan', 'ip' => $data['ip'], 'action' => 'unlock', 'result' => 'ok', 'meta' => ['by' => $request->user()?->id]]);

        return response()->json(['unlocked' => true]);
    }

    private function deviceLabel(string $userAgent): string
    {
        return match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'Mac',
            default => 'Khác',
        };
    }
}
