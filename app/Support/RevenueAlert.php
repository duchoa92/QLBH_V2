<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Repair;
use App\Models\Sale;
use App\Notifications\SystemNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * Cảnh báo ngưỡng doanh thu (thường dùng để biết khi nào sắp chạm mức chịu thuế).
 *
 * Chỉ có MỘT mốc: ngưỡng doanh thu NĂM. Ngày / tuần / tháng là cách xem, tự chia ra từ mốc năm:
 *  - năm  = ngưỡng năm;
 *  - tháng = ngưỡng năm ÷ 12;
 *  - tuần  = ngưỡng năm × 7 ÷ số ngày trong năm;
 *  - ngày  = ngưỡng năm ÷ số ngày trong năm.
 *
 * Nguồn tiền: "all" = toàn bộ doanh thu (giống Dashboard); "bank" = chỉ tiền vào tài khoản (chuyển khoản, thẻ),
 * có thể giới hạn ở một hoặc vài tài khoản ngân hàng đã chọn.
 */
class RevenueAlert
{
    /** Trạng thái phiếu sửa được coi là đã phát sinh doanh thu (giống DashboardController). */
    private const REPAIR_REVENUE_STATUSES = ['done', 'returned'];

    private const PERIOD_NAMES = ['day' => 'ngày', 'week' => 'tuần', 'month' => 'tháng', 'year' => 'năm'];

    public static function flag(string $key, bool $default): bool
    {
        return filter_var(setting($key, $default), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Số tài khoản ngân hàng đã chọn để tính (rỗng = tất cả tài khoản).
     *
     * @return array<int, string>
     */
    public static function selectedAccounts(): array
    {
        $raw = setting('tax_revenue_accounts', '[]');
        $list = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);

        return collect($list)
            ->map(fn ($number): string => trim((string) $number))
            ->filter(fn (string $number): bool => $number !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null null khi chưa bật hoặc chưa đặt ngưỡng
     */
    public static function evaluate(?Carbon $now = null): ?array
    {
        if (! self::flag('tax_revenue_alert_enabled', false)) {
            return null;
        }

        $yearThreshold = max(0, (int) setting('tax_revenue_threshold', 0));
        if ($yearThreshold <= 0) {
            return null;
        }

        $now ??= now();
        $period = array_key_exists((string) setting('tax_revenue_period', 'year'), self::PERIOD_NAMES)
            ? (string) setting('tax_revenue_period', 'year')
            : 'year';
        $source = setting('tax_revenue_source', 'all') === 'bank' ? 'bank' : 'all';
        $accounts = $source === 'bank' ? self::selectedAccounts() : [];
        $warnPercent = min(99, max(1, (int) setting('tax_revenue_warn_percent', 80)));

        $daysInYear = $now->isLeapYear() ? 366 : 365;
        $threshold = match ($period) {
            'day' => $yearThreshold / $daysInYear,
            'week' => $yearThreshold * 7 / $daysInYear,
            'month' => $yearThreshold / 12,
            default => (float) $yearThreshold,
        };
        $threshold = max(1.0, round($threshold));

        [$from, $to, $label, $periodKey] = self::range($period, $now);

        $revenue = self::revenue($from, $to, $source, $accounts);
        $percent = round($revenue / $threshold * 100, 1);

        $state = 'ok';
        if ($revenue >= $threshold) {
            $state = 'exceeded';
        } elseif ($percent >= $warnPercent) {
            $state = 'near';
        }

        // Xem theo ngày/tuần/tháng vẫn cho biết cả năm đã đi được bao nhiêu so với mốc năm.
        $yearRevenue = $revenue;
        if ($period !== 'year') {
            $yearRevenue = self::revenue($now->copy()->startOfYear(), $now->copy()->endOfYear(), $source, $accounts);
        }

        $accountText = match (count($accounts)) {
            0 => 'tài khoản',
            1 => 'tài khoản '.$accounts[0],
            default => count($accounts).' tài khoản',
        };

        return [
            'period' => $period,
            'period_name' => self::PERIOD_NAMES[$period],
            'period_label' => $label,
            'period_key' => $periodKey,
            'source' => $source,
            'accounts' => $accounts,
            'subject' => ($source === 'bank' ? "Tiền vào {$accountText} " : 'Doanh thu ').$label,
            'state' => $state,
            'revenue' => $revenue,
            'threshold' => $threshold,
            'remaining' => max(0.0, $threshold - $revenue),
            'over' => max(0.0, $revenue - $threshold),
            'percent' => $percent,
            'warn_percent' => $warnPercent,
            'year_threshold' => (float) $yearThreshold,
            'year_revenue' => $yearRevenue,
            'year_percent' => round($yearRevenue / $yearThreshold * 100, 1),
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string, 3: string} [từ, đến, nhãn kỳ, khóa kỳ]
     */
    private static function range(string $period, Carbon $now): array
    {
        return match ($period) {
            'day' => [$now->copy()->startOfDay(), $now->copy()->endOfDay(), 'hôm nay', $now->format('Y-m-d')],
            'week' => [
                $now->copy()->startOfWeek(Carbon::MONDAY),
                $now->copy()->endOfWeek(Carbon::SUNDAY),
                'tuần này',
                $now->format('o-\WW'),
            ],
            'month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth(), 'tháng '.$now->format('m/Y'), $now->format('Y-m')],
            default => [$now->copy()->startOfYear(), $now->copy()->endOfYear(), 'năm '.$now->year, (string) $now->year],
        };
    }

    /**
     * Doanh thu trong khoảng [from, to].
     *  - all: bán hàng POS + sửa chữa đã hoàn tất/trả khách (cùng cách tính với Dashboard);
     *  - bank: tiền thực nhận qua chuyển khoản/thẻ (cùng cách tính với ô "Chuyển khoản" ở Dashboard).
     *    Khi chọn tài khoản cụ thể chỉ tính hóa đơn bán hàng ghi đúng tài khoản đó (phiếu sửa chữa không lưu tài khoản nên không tính).
     *
     * @param  array<int, string>  $accounts
     */
    public static function revenue(Carbon $from, Carbon $to, string $source, array $accounts = []): float
    {
        if ($source === 'bank') {
            $sales = Sale::query()
                ->where('status', '!=', 'cancelled')
                ->whereBetween('created_at', [$from, $to])
                ->when($accounts !== [], fn ($query) => $query->whereIn('bank_account', $accounts));

            $bank = (float) (clone $sales)->sum('bank_received_amount');
            $bank += (float) (clone $sales)->where('payment_method', 'card')->sum('paid_amount');

            if ($accounts === []) {
                $bank += (float) Repair::query()
                    ->where('status', 'returned')
                    ->whereBetween('returned_at', [$from, $to])
                    ->whereIn('payment_method', ['bank', 'card'])
                    ->sum('paid_amount');
            }

            return $bank;
        }

        $pos = (float) Sale::query()
            ->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [$from, $to])
            ->sum('grand_total');

        $repair = (float) Repair::query()
            ->whereIn('status', self::REPAIR_REVENUE_STATUSES)
            ->whereRaw('COALESCE(returned_at, completed_at, updated_at) BETWEEN ? AND ?', [$from, $to])
            ->selectRaw('COALESCE(SUM(COALESCE(final_cost, estimated_cost, 0)), 0) as total')
            ->value('total');

        return $pos + $repair;
    }

    /**
     * Đưa cảnh báo lên chuông (thông báo lưu trong CSDL) khi sắp chạm hoặc vượt ngưỡng.
     * Mỗi kỳ + trạng thái + ngưỡng chỉ gửi một lần.
     */
    public static function notifyIfNeeded(): void
    {
        if (! self::flag('notice_bell_enabled', true)) {
            return;
        }

        $alert = self::evaluate();
        if ($alert === null || $alert['state'] === 'ok') {
            return;
        }

        $key = sprintf(
            'revenue-alert:%s:%s:%s:%d:%s:%s',
            $alert['period'],
            $alert['period_key'],
            $alert['state'],
            (int) $alert['year_threshold'],
            $alert['source'],
            md5(implode(',', $alert['accounts']))
        );
        if (! Cache::add('system_reminder:'.$key, true, now()->addYear())) {
            return;
        }

        $users = NotificationRecipients::withPermission('reports.view');
        if ($users->isEmpty()) {
            return;
        }

        $money = fn (float $value): string => number_format($value, 0, ',', '.').' đ';
        $exceeded = $alert['state'] === 'exceeded';
        $yearNote = $alert['period'] === 'year'
            ? ''
            : " Cả năm đã đạt {$alert['year_percent']}% ngưỡng năm {$money($alert['year_threshold'])}.";

        $message = $exceeded
            ? "{$alert['subject']} đã đạt {$money($alert['revenue'])} ({$alert['percent']}% ngưỡng {$alert['period_name']} {$money($alert['threshold'])}), vượt {$money($alert['over'])}.{$yearNote}"
            : "{$alert['subject']} đã đạt {$money($alert['revenue'])} ({$alert['percent']}% ngưỡng {$alert['period_name']} {$money($alert['threshold'])}), còn {$money($alert['remaining'])} nữa là chạm ngưỡng.{$yearNote}";

        $details = [
            ['label' => 'Nội dung tính', 'value' => (string) $alert['subject']],
            ['label' => 'Đã đạt', 'value' => $money($alert['revenue']).' ('.$alert['percent'].'%)'],
            ['label' => 'Ngưỡng '.$alert['period_name'], 'value' => $money($alert['threshold'])],
            ['label' => $exceeded ? 'Đã vượt' : 'Còn lại đến ngưỡng', 'value' => $money($exceeded ? $alert['over'] : $alert['remaining'])],
        ];
        if ($alert['period'] !== 'year') {
            $details[] = ['label' => 'Ngưỡng năm', 'value' => $money($alert['year_threshold']).' (cả năm đạt '.$alert['year_percent'].'%)'];
        }

        Notification::send($users, new SystemNotification(
            ($exceeded ? 'Đã vượt ngưỡng doanh thu ' : 'Sắp đến ngưỡng doanh thu ').$alert['period_name'],
            $message,
            'warning',
            route('tax-declaration.index', [], false),
            [
                'reminder_key' => $key, 'reminder_kind' => 'revenue_alert', 'required_permission' => 'reports.view',
                'level' => $exceeded ? 'danger' : 'warning',
                'short' => $exceeded
                    ? "Đã vượt {$money($alert['over'])} ({$alert['percent']}% ngưỡng {$alert['period_name']})"
                    : "Đã đạt {$alert['percent']}% ngưỡng {$alert['period_name']}, còn {$money($alert['remaining'])}",
                'details' => $details,
                'action_label' => 'Xem kê khai thuế',
            ]
        ));
    }
}
