<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecurringExpense extends Model
{
    protected $fillable = ['category', 'calc_type', 'last_index', 'unit_price', 'description', 'amount', 'due_day', 'interval_months', 'start_month', 'remind_days', 'payment_method', 'recipient', 'note', 'is_active', 'user_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'unit_price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    /** Tháng làm mốc của chu kỳ (Y-m): tháng bắt đầu đã chọn, không có thì tháng tạo lịch. */
    public function anchorPeriod(): string
    {
        return $this->start_month ?: ($this->created_at?->format('Y-m') ?? now()->format('Y-m'));
    }

    /** Lịch này có đến hạn trong kỳ Y-m không (hàng tháng: luôn có; hàng quý: cách đúng 3 tháng kể từ mốc...). */
    public function isDueInPeriod(string $period): bool
    {
        $interval = max(1, (int) $this->interval_months);
        if ($interval === 1) {
            return true;
        }

        [$anchorYear, $anchorMonth] = array_map('intval', explode('-', $this->anchorPeriod()));
        [$year, $month] = array_map('intval', explode('-', $period));
        $diff = ($year - $anchorYear) * 12 + ($month - $anchorMonth);

        return $diff >= 0 && $diff % $interval === 0;
    }

    /** Kỳ (Y-m) đến hạn gần nhất tính từ $period trở đi. */
    public function nextDuePeriod(string $period): string
    {
        $interval = max(1, (int) $this->interval_months);
        if ($interval === 1) {
            return $period;
        }

        [$anchorYear, $anchorMonth] = array_map('intval', explode('-', $this->anchorPeriod()));
        [$year, $month] = array_map('intval', explode('-', $period));
        $anchor = $anchorYear * 12 + $anchorMonth - 1;
        $diff = max(0, $year * 12 + $month - 1 - $anchor);
        $next = $anchor + (int) ceil($diff / $interval) * $interval;

        return sprintf('%04d-%02d', intdiv($next, 12), $next % 12 + 1);
    }

    /** Các tháng trong năm có đến hạn, ví dụ quý bắt đầu tháng 1: [1, 4, 7, 10]. */
    public function dueMonths(): array
    {
        $interval = max(1, (int) $this->interval_months);
        $anchorMonth = (int) explode('-', $this->anchorPeriod())[1];

        // Chu kỳ 2 năm trở lên không có danh sách tháng lặp lại trong mọi năm.
        // Kỳ cụ thể được tính bằng isDueInPeriod(); tránh intdiv(12, interval)=0.
        if ($interval > 12) {
            return [];
        }

        return collect(range(0, intdiv(12, $interval) - 1))
            ->map(fn (int $step) => (($anchorMonth - 1 + $step * $interval) % 12) + 1)
            ->sort()->values()->all();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(RecurringExpensePayment::class);
    }
}
