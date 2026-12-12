<?php

namespace App\Services\Portal;

use App\Models\Promotion;
use Carbon\CarbonInterface;

class PromotionService
{
    /** Hệ số nhân điểm tại thời điểm $at (1.0 nếu không có chương trình nhân điểm nào đang chạy). */
    public static function earnMultiplier(CarbonInterface $at, bool $includeEnded = false): float
    {
        $best = 1.0;
        $programs = Promotion::query()
            ->where('type', 'multiplier')
            ->when($includeEnded, fn ($query) => $query->whereIn('status', ['active', 'ended']), fn ($query) => $query->where('status', 'active'))
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $at))
            ->get();
        foreach ($programs as $program) {
            $config = (array) $program->config;
            $weekdays = array_map('intval', (array) ($config['weekdays'] ?? [])); // 0 = Chủ nhật ... 6 = Thứ bảy
            if ($weekdays !== [] && ! in_array((int) $at->dayOfWeek, $weekdays, true)) {
                continue;
            }
            $best = max($best, max(1.0, (float) ($config['factor'] ?? 1)));
        }

        return min($best, 10.0);
    }
}
