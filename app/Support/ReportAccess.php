<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;

/**
 * Super Admin chọn các mục báo cáo mà vai trò khác được xem. Super Admin luôn xem được tất cả.
 */
class ReportAccess
{
    public const KEY = 'report_hidden_sections';

    public const SECTIONS = [
        'revenue' => 'Doanh thu',
        'profit' => 'Lợi nhuận',
        'best-sellers' => 'Bán chạy',
        'inventory' => 'Hàng tồn',
        'debts' => 'Công nợ',
    ];

    /** @return array<int, string> */
    public static function hidden(): array
    {
        $raw = json_decode((string) setting(self::KEY, '[]'), true);

        return array_values(array_intersect(array_keys(self::SECTIONS), is_array($raw) ? $raw : []));
    }

    public static function setHidden(array $sections): void
    {
        Setting::set(self::KEY, json_encode(array_values(array_intersect(array_keys(self::SECTIONS), $sections))));
    }

    /** @return array<int, string> */
    public static function visibleFor(?User $user): array
    {
        if ($user?->isSuperAdmin()) {
            return array_keys(self::SECTIONS);
        }

        return array_values(array_diff(array_keys(self::SECTIONS), self::hidden()));
    }

    public static function can(?User $user, string $section): bool
    {
        return in_array($section, self::visibleFor($user), true);
    }
}
