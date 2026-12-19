<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Công tắc "điều chỉnh thời gian nhập hàng / bán hàng" do Super Admin bật/tắt (trang Trung tâm dữ liệu).
 * - Super Admin luôn được điều chỉnh.
 * - Người khác chỉ được khi công tắc đang bật.
 * Mặc định: nhập hàng BẬT (giữ hành vi cũ), bán hàng TẮT.
 */
class TimeAdjustment
{
    public const IMPORT_KEY = 'allow_adjust_import_time';
    public const SALE_KEY = 'allow_adjust_sale_time';

    public static function importEnabled(): bool
    {
        return filter_var(setting(self::IMPORT_KEY, true), FILTER_VALIDATE_BOOLEAN);
    }

    public static function saleEnabled(): bool
    {
        return filter_var(setting(self::SALE_KEY, false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function canAdjustImport(?User $user): bool
    {
        return (bool) $user && ($user->isSuperAdmin() || self::importEnabled());
    }

    public static function canAdjustSale(?User $user): bool
    {
        return (bool) $user && ($user->isSuperAdmin() || self::saleEnabled());
    }

    /**
     * Thời điểm ghi cho phiếu nhập: giá trị người dùng chọn nếu được phép, ngược lại giữ ngày cũ (khi sửa) hoặc giờ máy chủ.
     */
    public static function resolveImportDate(?User $user, mixed $input, mixed $existing = null): Carbon
    {
        $existing = $existing ? Carbon::parse($existing) : null;

        if (! self::canAdjustImport($user) || blank($input)) {
            return $existing ?? now();
        }

        $picked = Carbon::parse($input);
        // Chỉ chọn ngày (không có giờ): giữ giờ cũ nếu cùng ngày, ngược lại dùng giờ hiện tại.
        if (is_string($input) && strlen(trim($input)) <= 10) {
            if ($existing && $existing->isSameDay($picked)) {
                return $existing;
            }
            $picked = $picked->setTimeFrom(now());
        }

        return $picked;
    }

    /**
     * Thời gian bán mới của hóa đơn khi sửa. Trả null nếu không đổi / không được phép.
     */
    public static function resolveSaleDate(?User $user, mixed $input, mixed $current = null): ?Carbon
    {
        if (blank($input) || ! self::canAdjustSale($user)) {
            return null;
        }

        $picked = Carbon::parse($input);
        if ($current && $picked->equalTo(Carbon::parse($current)->startOfMinute())) {
            return null;
        }
        if ($picked->isFuture()) {
            throw ValidationException::withMessages(['sold_at' => 'Thời gian bán không được ở tương lai.']);
        }

        return $picked;
    }
}
