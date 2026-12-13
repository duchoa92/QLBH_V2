<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerDebt;
use App\Models\Sale;
use App\Models\SaleHistory;
use Illuminate\Support\Collection;

class SaleHistoryService
{
    public function record(Sale $sale, string $action, array $data): void
    {
        SaleHistory::query()->create($data + [
            'sale_id' => $sale->id,
            'customer_id' => $sale->customer_id,
            'action' => $action,
            'user_id' => auth()->id(),
        ]);
    }

    /**
     * Ghi lịch sử sửa đơn. Đổi khách thì ghi 2 dòng (khách cũ, khách mới).
     * $before / $after: ['customer_id', 'total', 'debt', 'paid', 'discount', 'fee', 'lines']
     */
    public function recordEdit(Sale $sale, array $before, array $after, ?string $reason): void
    {
        $changes = $this->describeChanges($before, $after);
        $oldId = $before['customer_id'] ? (int) $before['customer_id'] : null;
        $newId = $after['customer_id'] ? (int) $after['customer_id'] : null;
        $reason = filled($reason) ? trim($reason) : null;
        if ($changes === [] && $reason === null && $oldId === $newId) return;

        $base = ['reason' => $reason, 'old_total' => $before['total'], 'new_total' => $after['total']];
        if ($oldId === $newId) {
            $this->record($sale, 'edit', $base + [
                'customer_id' => $newId, 'changes' => $changes,
                'old_debt' => $before['debt'], 'new_debt' => $after['debt'],
            ]);

            return;
        }

        $names = Customer::withTrashed()->whereKey(array_filter([$oldId, $newId]))->pluck('full_name', 'id');
        if ($oldId) {
            $this->record($sale, 'edit', $base + [
                'customer_id' => $oldId,
                'changes' => ['Chuyển hóa đơn sang ' . ($newId ? 'khách ' . ($names[$newId] ?? '') : 'khách lẻ'), ...$changes],
                'old_debt' => $before['debt'], 'new_debt' => 0,
            ]);
        }
        if ($newId) {
            $this->record($sale, 'edit', $base + [
                'customer_id' => $newId,
                'changes' => ['Nhận hóa đơn chuyển từ ' . ($oldId ? 'khách ' . ($names[$oldId] ?? '') : 'khách lẻ'), ...$changes],
                'old_debt' => 0, 'new_debt' => $after['debt'],
            ]);
        }
    }

    /** Dòng: ['key', 'name', 'quantity', 'price', 'discount'] */
    private function describeChanges(array $before, array $after): array
    {
        $group = fn (array $lines) => collect($lines)->groupBy('key')->map(fn (Collection $rows) => [
            'name' => $rows->first()['name'],
            'quantity' => (int) $rows->sum('quantity'),
            'price' => (float) $rows->first()['price'],
            'discount' => (float) $rows->sum('discount'),
        ]);
        $old = $group($before['lines']);
        $new = $group($after['lines']);
        $changes = [];

        foreach ($old as $key => $line) {
            $next = $new->get($key);
            if (! $next) {
                $changes[] = "Bỏ {$line['name']} (SL {$line['quantity']})";
                continue;
            }
            if ($next['quantity'] !== $line['quantity']) $changes[] = "{$line['name']}: SL {$line['quantity']} → {$next['quantity']}";
            if (abs($next['price'] - $line['price']) >= 0.01) $changes[] = "{$line['name']}: đơn giá {$this->money($line['price'])} → {$this->money($next['price'])}";
            if (abs($next['discount'] - $line['discount']) >= 0.01) $changes[] = "{$line['name']}: giảm giá {$this->money($line['discount'])} → {$this->money($next['discount'])}";
        }
        foreach ($new->diffKeys($old) as $line) {
            $changes[] = "Thêm {$line['name']} (SL {$line['quantity']})";
        }

        foreach (['discount' => 'Chiết khấu hóa đơn', 'fee' => 'Phí phụ thu', 'total' => 'Tổng tiền', 'paid' => 'Đã thanh toán'] as $field => $label) {
            if (abs($before[$field] - $after[$field]) >= 0.01) {
                $changes[] = "{$label}: {$this->money($before[$field])} → {$this->money($after[$field])}";
            }
        }

        return $changes;
    }

    private function money(float $value): string
    {
        return number_format($value, 0, ',', '.') . ' đ';
    }

    /**
     * Lịch sử của từng hóa đơn cho một khách: [sale_id => [sự kiện...]].
     * Đơn đã hủy trước khi có bảng lịch sử được dựng lại từ dữ liệu sẵn có.
     */
    public function eventsBySale(int $customerId, Collection $sales): array
    {
        $histories = SaleHistory::query()->with('user:id,name')->where('customer_id', $customerId)
            ->whereIn('sale_id', $sales->pluck('id'))->orderBy('id')->get()->groupBy('sale_id');
        $result = [];

        foreach ($sales as $sale) {
            $rows = $histories->get($sale->id, collect());
            $events = $rows->map(fn (SaleHistory $row) => [
                'at' => $row->created_at,
                'label' => SaleHistory::ACTIONS[$row->action] ?? $row->action,
                'reason' => $row->reason,
                'changes' => $row->changes ?? [],
                'by' => $row->user?->name,
            ]);

            if ((int) $sale->customer_id === $customerId) {
                $firstLogged = $rows->firstWhere('action', 'cancel_items')?->created_at?->copy()->subSeconds(10);
                $legacy = $sale->cancelledItems
                    ->filter(fn ($item) => ! $firstLogged || ($item->cancelled_at && $item->cancelled_at->lt($firstLogged)))
                    ->groupBy(fn ($item) => (string) $item->cancelled_at);
                foreach ($legacy as $items) {
                    $events->push([
                        'at' => $items->first()->cancelled_at,
                        'label' => SaleHistory::ACTIONS['cancel_items'],
                        'reason' => $items->first()->reason,
                        'changes' => $items->map(fn ($item) => "Hủy {$item->product_name} (SL {$item->quantity})")->values()->all(),
                        'by' => null,
                    ]);
                }
                if ($sale->status === 'cancelled' && ! $rows->contains('action', 'cancel')) {
                    $events->push([
                        'at' => $sale->cancelled_at ? \Illuminate\Support\Carbon::parse($sale->cancelled_at) : $sale->updated_at,
                        'label' => SaleHistory::ACTIONS['cancel'],
                        'reason' => $sale->cancel_reason,
                        'changes' => [],
                        'by' => null,
                    ]);
                }
            }

            $result[$sale->id] = $events->sortByDesc('at')->map(fn (array $event) => [
                ...$event,
                'at' => $event['at']?->format('d/m/Y H:i'),
            ])->values()->all();
        }

        return $result;
    }

    /**
     * Lịch sử công nợ: phiếu nợ/thu trong sổ, cộng các lần sửa đơn.
     * Đơn đã sửa thì hiện nợ ban đầu rồi từng lần tăng/giảm (sổ chỉ giữ số mới nhất).
     */
    public function debtTimeline(int $customerId, int $limit = 30): array
    {
        $changeActions = ['edit', 'cancel_items'];
        $histories = SaleHistory::query()->with(['user:id,name', 'sale:id,code,created_at'])
            ->where('customer_id', $customerId)->whereIn('action', $changeActions)
            ->where(fn ($query) => $query->where('old_debt', '>', 0)->orWhere('new_debt', '>', 0))
            ->orderBy('id')->get();

        $editedSaleIds = SaleHistory::query()->whereIn('action', $changeActions)->select('sale_id');

        $ledger = CustomerDebt::query()->with(['source', 'user:id,name'])->where('customer_id', $customerId)
            ->where(fn ($query) => $query->where('type', '!=', 'increase')
                ->orWhereNull('source_type')
                ->orWhere('source_type', '!=', Sale::class)
                ->orWhereNotIn('source_id', $editedSaleIds))
            ->latest()->limit($limit)->get()
            ->map(function (CustomerDebt $entry) {
                $cancelled = $entry->source instanceof Sale && $entry->type === 'decrease'
                    && str_starts_with((string) $entry->note, 'Hoàn tác công nợ do hủy');
                $reason = $cancelled ? $entry->source->cancel_reason : null;

                return [
                    'id' => 'd' . $entry->id,
                    'at' => $entry->created_at,
                    'type' => $entry->type,
                    'title' => $cancelled ? 'Hủy hóa đơn' : null,
                    'amount' => (float) $entry->amount,
                    'method' => $entry->payment_method,
                    'note' => $entry->note . ($reason ? "\nLý do: {$reason}" : ''),
                    'code' => $entry->source?->code,
                    'by' => $entry->user?->name,
                ];
            });

        $changes = $histories->groupBy('sale_id')->flatMap(function (Collection $rows) {
            $first = $rows->first();
            $events = [];
            if ($first->old_debt > 0) {
                $events[] = [
                    'id' => 's' . $first->sale_id,
                    'at' => $first->sale?->created_at,
                    'type' => 'increase',
                    'title' => null,
                    'amount' => $first->old_debt,
                    'method' => null,
                    'note' => 'Mua nợ - số còn thiếu trước khi sửa đơn',
                    'code' => $first->sale?->code,
                    'by' => null,
                ];
            }
            foreach ($rows as $row) {
                $delta = round($row->new_debt - $row->old_debt, 2);
                $events[] = [
                    'id' => 'h' . $row->id,
                    'at' => $row->created_at,
                    'type' => $delta > 0 ? 'increase' : ($delta < 0 ? 'decrease' : 'info'),
                    'title' => SaleHistory::ACTIONS[$row->action] ?? $row->action,
                    'amount' => abs($delta),
                    'method' => null,
                    'note' => implode("\n", array_filter([
                        ...($row->changes ?? []),
                        $row->reason ? "Lý do: {$row->reason}" : null,
                    ])),
                    'code' => $row->sale?->code,
                    'by' => $row->user?->name,
                ];
            }

            return $events;
        });

        return $ledger->concat($changes)->sortByDesc('at')->take($limit)->map(function (array $entry) {
            $entry['date'] = $entry['at']?->format('d/m/Y H:i');
            unset($entry['at']);

            return $entry;
        })->values()->all();
    }
}
