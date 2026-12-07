<?php

namespace App\Support;

use App\Models\PortalAccessLog;
use Illuminate\Http\Request;

/** Phiên đăng nhập, kênh truy cập (LAN / từ xa) và nhật ký của cổng khách hàng. */
final class PortalAccess
{
    public const SESSION_CUSTOMER = 'portal.customer_id';
    public const SESSION_VIA = 'portal.via';
    public const MAX_FAILURES = 5;
    public const LOCK_MINUTES = 15;

    /** 'remote' khi vào qua Tailscale Funnel/Internet, 'lan' khi từ địa chỉ mạng nội bộ. */
    public static function channel(Request $request): string
    {
        if ($request->headers->has('Tailscale-Funnel-Request')) {
            return 'remote';
        }
        $ip = (string) $request->ip();
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        return $public ? 'remote' : 'lan';
    }

    public static function customerId(Request $request): ?int
    {
        $id = $request->session()->get(self::SESSION_CUSTOMER);

        return $id ? (int) $id : null;
    }

    public static function login(Request $request, int $customerId, string $via): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_CUSTOMER, $customerId);
        $request->session()->put(self::SESSION_VIA, $via);
    }

    public static function logout(Request $request): void
    {
        $request->session()->forget([self::SESSION_CUSTOMER, self::SESSION_VIA]);
    }

    public static function log(Request $request, string $action, string $result, ?int $customerId = null, array $meta = []): void
    {
        try {
            PortalAccessLog::query()->create([
                'channel' => self::channel($request),
                'ip' => mb_substr((string) $request->ip(), 0, 45),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'action' => $action,
                'result' => $result,
                'customer_id' => $customerId,
                'device_id' => self::deviceId($request),
                'meta' => $meta ?: null,
            ]);
        } catch (\Throwable) {
            // Nhật ký lỗi không được làm hỏng thao tác của khách.
        }
    }

    /** Thiết bị (theo IP) bị tạm khóa nếu nhập sai/nhận diện sai quá nhiều lần gần đây; nhân viên "mở khóa" sẽ xóa bộ đếm. */
    public static function deviceLocked(string $ip): bool
    {
        $lastUnlock = PortalAccessLog::query()->where('ip', $ip)->where('action', 'unlock')->max('created_at');
        $query = PortalAccessLog::query()
            ->where('ip', $ip)
            ->where('result', 'fail')
            ->where('created_at', '>=', now()->subMinutes(self::LOCK_MINUTES));
        if ($lastUnlock) {
            $query->where('created_at', '>', $lastUnlock);
        }

        return $query->count() >= self::MAX_FAILURES;
    }

    /** Mã thiết bị do trang khách tự sinh và gửi kèm mỗi yêu cầu (header X-Device-Id); bỏ qua nếu sai định dạng. */
    public static function deviceId(Request $request): ?string
    {
        $value = (string) $request->header('X-Device-Id', '');

        return preg_match('/^[a-f0-9]{16,40}$/', $value) ? $value : null;
    }

    public static function enabled(): bool
    {
        return filter_var(setting('portal_enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    public static function remoteEnabled(): bool
    {
        return filter_var(setting('portal_remote_enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    public static function holdDays(): int
    {
        return min(60, max(1, (int) setting('portal_hold_days', 7)));
    }

    /** Chuẩn hóa số điện thoại về các dạng có thể đang lưu (0912..., +84912..., 84912...). */
    public static function phoneVariants(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '84') && strlen($digits) >= 11) {
            $digits = '0'.substr($digits, 2);
        }
        if ($digits === '' || strlen($digits) < 9) {
            return [];
        }

        return array_values(array_unique([$digits, '+84'.substr($digits, 1), '84'.substr($digits, 1)]));
    }
}
