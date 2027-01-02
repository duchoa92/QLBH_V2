<?php

namespace App\Http\Controllers;

use App\Models\WorkShift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class WorkShiftController extends Controller
{
    private const DENOMINATIONS = [500000, 200000, 100000, 50000, 20000, 10000, 5000, 2000, 1000];

    public function index(): Response
    {
        return Inertia::render('WorkShifts/History', [
            'shifts' => $this->recentShifts(true),
        ]);
    }

    public function current(): JsonResponse
    {
        $shift = WorkShift::currentFor(auth()->id());

        return response()->json([
            'shift' => $shift ? $this->summary($shift) : null,
            // Lần kiểm kê cuối ca gần nhất (của cửa hàng) để gợi ý sẵn số liệu đầu ca.
            'last_count' => $shift ? null : $this->lastCount(),
            'prompt_dismissed' => (bool) request()->session()->get('work_shift_auto_open_dismissed', false),
        ]);
    }

    private function lastCount(): ?array
    {
        $last = WorkShift::query()->whereNotNull('closed_at')->whereNotNull('closing_amount')->orderByDesc('closed_at')->first();

        return $last ? [
            'closing_amount' => (float) $last->closing_amount,
            'closing_denominations' => $last->closing_denominations,
            'closing_bank_balances' => $last->closing_bank_balances,
            'closed_at' => $last->closed_at?->format('d/m/Y H:i'),
        ] : null;
    }

    public function dismissPrompt(Request $request): JsonResponse
    {
        $request->session()->put('work_shift_auto_open_dismissed', true);

        return response()->json(['dismissed' => true]);
    }

    public function history(): JsonResponse
    {
        return response()->json(['shifts' => $this->recentShifts()]);
    }

    private function recentShifts(bool $allUsers = false)
    {
        return WorkShift::query()
            ->when(! $allUsers, fn ($query) => $query->where('user_id', auth()->id()))
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', now()->subDays(30))
            ->with('user:id,name')
            ->orderByDesc('closed_at')
            ->get()
            ->map(fn (WorkShift $shift): array => $this->summary($shift) + [
                'closed_date' => $shift->closed_at?->toDateString(),
                'user_name' => $shift->user?->name,
            ]);
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate([
            'denominations' => ['required', 'array'],
            'denominations.*' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'cash_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'bank_balances' => ['nullable', 'array', 'max:10'],
            'bank_balances.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
        ]);
        $countEnabled = filter_var(setting('work_shift_opening_count_enabled', true), FILTER_VALIDATE_BOOLEAN);
        $denominations = $countEnabled ? ($data['denominations'] ?? []) : [];
        $this->validateDenominations($denominations);
        $openingAmount = $countEnabled
            ? (isset($data['cash_amount']) ? (float) $data['cash_amount'] : $this->totalFromDenominations($denominations))
            : 0;

        $shift = DB::transaction(function () use ($data, $denominations, $openingAmount, $countEnabled): WorkShift {
            WorkShift::query()
                ->where('user_id', auth()->id())
                ->whereNull('closed_at')
                ->lockForUpdate()
                ->first();

            if (WorkShift::query()->where('user_id', auth()->id())->whereNull('closed_at')->exists()) {
                abort(422, 'Bạn đang có ca làm chưa kết thúc.');
            }

            return WorkShift::create([
                'user_id' => auth()->id(),
                'opening_amount' => $openingAmount,
                'opening_denominations' => $countEnabled ? $denominations : null,
                'opening_bank_balances' => $countEnabled ? ($data['bank_balances'] ?? []) : [],
                'opened_at' => now(),
            ]);
        });

        $request->session()->put('work_shift_auto_open_dismissed', true);

        return response()->json(['shift' => $this->summary($shift)], 201);
    }

    public function close(Request $request): JsonResponse
    {
        $data = $request->validate([
            'denominations' => ['required', 'array'],
            'denominations.*' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'cash_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'bank_balances' => ['nullable', 'array', 'max:10'],
            'bank_balances.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
        ]);
        $denominations = $data['denominations'] ?? [];
        $this->validateDenominations($denominations);
        $closingAmount = isset($data['cash_amount']) ? (float) $data['cash_amount'] : $this->totalFromDenominations($denominations);

        $shift = DB::transaction(function () use ($data, $denominations, $closingAmount): WorkShift {
            $shift = WorkShift::query()
                ->where('user_id', auth()->id())
                ->whereNull('closed_at')
                ->lockForUpdate()
                ->firstOrFail();

            $cashCollected = $this->cashCollectedFor($shift);
            $customerDebt = $this->customerDebtFor($shift);

            $shift->update([
                'cash_collected' => $cashCollected,
                'customer_debt_amount' => $customerDebt,
                'expected_cash' => (float) $shift->opening_amount + $cashCollected,
                'closing_amount' => $closingAmount,
                'closing_denominations' => $denominations,
                'closing_bank_balances' => $data['bank_balances'] ?? [],
                'closed_at' => now(),
            ]);

            return $shift->refresh();
        });

        $request->session()->put('work_shift_auto_open_dismissed', true);

        return response()->json(['summary' => $this->summary($shift)]);
    }

    private function summary(WorkShift $shift): array
    {
        $sales = $shift->sales()->where('status', '!=', 'cancelled');
        $bankCollection = $this->bankCollectionFor($shift);
        $expectedBankBalances = $shift->opening_bank_balances ?? [];
        foreach ($bankCollection['by_account'] as $key => $amount) {
            $expectedBankBalances[$key] = (float) ($expectedBankBalances[$key] ?? 0) + $amount;
        }
        $cashCollected = $shift->cash_collected === null
            ? $this->cashCollectedFor($shift)
            : (float) $shift->cash_collected;
        $expectedCash = $shift->expected_cash === null
            ? (float) $shift->opening_amount + $cashCollected
            : (float) $shift->expected_cash;
        // Luôn tính lại: khách trả nợ sau đó thì ca không còn hiện khoản nợ đã trả.
        $customerDebt = $this->customerDebtFor($shift);

        return [
            'id' => $shift->id,
            'user_id' => $shift->user_id,
            'opening_amount' => (float) $shift->opening_amount,
            'opening_denominations' => $shift->opening_denominations,
            'opening_bank_balances' => $shift->opening_bank_balances,
            'bank_collected' => $bankCollection['by_account'],
            'expected_bank_balances' => $expectedBankBalances,
            'bank_sales' => $bankCollection['sales'],
            'cash_collected' => $cashCollected,
            'customer_debt_amount' => $customerDebt,
            'expected_cash' => $expectedCash,
            'closing_amount' => $shift->closing_amount === null ? null : (float) $shift->closing_amount,
            'closing_denominations' => $shift->closing_denominations,
            'closing_bank_balances' => $shift->closing_bank_balances,
            'difference' => $shift->closing_amount === null ? null : (float) $shift->closing_amount - $expectedCash,
            'opened_at' => $shift->opened_at?->format('d/m/Y H:i'),
            'closed_at' => $shift->closed_at?->format('d/m/Y H:i'),
            'sale_count' => (int) (clone $sales)->count(),
            'repair_count' => (int) $this->returnedRepairs($shift)->count(),
        ];
    }

    private function bankCollectionFor(WorkShift $shift): array
    {
        $accounts = $this->configuredBankAccounts();
        $byAccount = [];
        foreach ($accounts as $account) {
            $byAccount[$account['key']] = 0.0;
        }

        $bankSales = $shift->sales()
            ->where('status', '!=', 'cancelled')
            ->where('bank_received_amount', '>', 0)
            ->orderBy('created_at')
            ->get(['id', 'code', 'bank_account', 'bank_received_amount', 'created_at']);

        $accountKeyFor = function (?string $bankAccount) use ($accounts): array {
            $account = collect($accounts)->first(fn (array $item): bool => (string) ($item['bank_account'] ?? '') === (string) ($bankAccount ?? ''));

            return [$account, $account['key'] ?? ($bankAccount ?: 'unassigned')];
        };

        $sales = $bankSales->map(function ($sale) use ($accountKeyFor, &$byAccount): array {
            [$account, $key] = $accountKeyFor($sale->bank_account);
            $amount = (float) $sale->bank_received_amount;
            $byAccount[$key] = (float) ($byAccount[$key] ?? 0) + $amount;

            return [
                'id' => $sale->id,
                'code' => $sale->code,
                'bank_account' => $sale->bank_account,
                'bank_name' => $account['bank_name'] ?? null,
                'amount' => $amount,
                'created_at' => $sale->created_at?->format('d/m/Y H:i'),
            ];
        })->values()->all();

        // Phiếu sửa thu bằng chuyển khoản/thẻ. Phiếu chưa chọn tài khoản nhận: nếu cửa hàng chỉ có
        // một tài khoản thì tính vào tài khoản đó, ngược lại để "chưa xác định".
        $singleAccountKey = count($accounts) === 1 ? $accounts[0]['key'] : null;
        $repairPayments = $this->returnedRepairs($shift)
            ->whereIn('payment_method', ['bank', 'card'])
            ->whereColumn('paid_amount', '>', 'change_amount')
            ->orderBy('returned_at')
            ->get(['id', 'code', 'paid_amount', 'change_amount', 'returned_at'])
            ->map(function ($repair) use ($singleAccountKey, $accounts, &$byAccount): array {
                $key = $singleAccountKey ?? 'unassigned';
                $amount = (float) $repair->paid_amount - (float) $repair->change_amount;
                $byAccount[$key] = (float) ($byAccount[$key] ?? 0) + $amount;
                $account = collect($accounts)->first(fn (array $item): bool => $item['key'] === $key);

                return [
                    'id' => 'repair-' . $repair->id,
                    'code' => $repair->code,
                    'bank_account' => $account['bank_account'] ?? null,
                    'bank_name' => $account['bank_name'] ?? null,
                    'amount' => $amount,
                    'created_at' => $repair->returned_at?->format('d/m/Y H:i'),
                ];
            })->values()->all();
        $mixedPayments = $this->returnedRepairs($shift)
            ->where('payment_method', 'mixed')
            ->where('bank_received_amount', '>', 0)
            ->orderBy('returned_at')
            ->get(['id', 'code', 'bank_account', 'bank_received_amount', 'returned_at'])
            ->map(function ($repair) use ($accountKeyFor, &$byAccount): array {
                [$account, $key] = $accountKeyFor($repair->bank_account);
                $amount = (float) $repair->bank_received_amount;
                $byAccount[$key] = (float) ($byAccount[$key] ?? 0) + $amount;

                return [
                    'id' => 'repair-' . $repair->id,
                    'code' => $repair->code,
                    'bank_account' => $repair->bank_account,
                    'bank_name' => $account['bank_name'] ?? null,
                    'amount' => $amount,
                    'created_at' => $repair->returned_at?->format('d/m/Y H:i'),
                ];
            })->values()->all();
        $sales = array_merge($sales, $repairPayments, $mixedPayments);

        return ['by_account' => $byAccount, 'sales' => $sales];
    }

    private function configuredBankAccounts(): array
    {
        $accounts = json_decode((string) setting('bank_accounts', '[]'), true) ?: [];
        $accounts = array_values(array_filter($accounts, fn ($account) => filled($account['bank_account'] ?? null)));

        if ($accounts === [] && filled(setting('bank_account', ''))) {
            $accounts[] = [
                'id' => 'default',
                'bank_name' => 'Ngân hàng',
                'bank_account' => setting('bank_account', ''),
            ];
        }

        return array_map(function (array $account): array {
            $account['key'] = (string) (($account['id'] ?? null) ?: $account['bank_account']);

            return $account;
        }, $accounts);
    }

    private function validateDenominations(array $denominations): void
    {
        $invalid = array_diff(array_map('intval', array_keys($denominations)), self::DENOMINATIONS);
        if ($invalid !== []) {
            abort(422, 'Mệnh giá tiền không hợp lệ.');
        }
    }

    private function totalFromDenominations(array $denominations): int
    {
        $total = 0;

        foreach ($denominations as $value => $count) {
            $total += (int) $value * (int) $count;
        }

        return $total;
    }

    /** Phiếu sửa đã trả khách và thu tiền trong ca. */
    private function returnedRepairs(WorkShift $shift)
    {
        return $shift->repairs()->where('status', 'returned');
    }

    /** Tiền mặt thực thu trong ca: đơn bán hàng + phiếu sửa thu tiền mặt (đã trừ tiền thối). */
    private function cashCollectedFor(WorkShift $shift): float
    {
        $sales = (float) $shift->sales()
            ->where('status', '!=', 'cancelled')
            ->selectRaw('COALESCE(SUM(CASE WHEN cash_received_amount > change_amount THEN cash_received_amount - change_amount ELSE 0 END), 0) as total')
            ->value('total');
        $repairs = (float) $this->returnedRepairs($shift)
            ->where('payment_method', 'cash')
            ->selectRaw('COALESCE(SUM(CASE WHEN paid_amount > change_amount THEN paid_amount - change_amount ELSE 0 END), 0) as total')
            ->value('total');
        // Phiếu sửa thanh toán kết hợp tiền mặt + chuyển khoản: chỉ phần tiền mặt vào két.
        $mixedRepairs = (float) $this->returnedRepairs($shift)
            ->where('payment_method', 'mixed')
            ->sum('cash_received_amount');

        return $sales + $repairs + $mixedRepairs + $this->cashMovementsFor($shift);
    }

    /** Khoảng thời gian của ca: từ lúc mở đến lúc đóng (đang mở thì đến hiện tại). */
    private function shiftWindow(WorkShift $shift): array
    {
        return [$shift->opened_at ?? $shift->created_at, $shift->closed_at ?? now()];
    }

    /**
     * Tiền mặt vào/ra két ngoài đơn bán và phiếu sửa, do chính nhân viên ca thực hiện trong thời gian ca:
     * thu nợ khách bằng tiền mặt (+), hoàn tiền mặt cho khách khi trả/đổi hàng (-), khách bù thêm tiền mặt khi đổi hàng (+).
     */
    private function cashMovementsFor(WorkShift $shift): float
    {
        [$from, $to] = $this->shiftWindow($shift);
        if (! $from) {
            return 0.0;
        }

        $debtCollected = (float) \App\Models\CustomerDebt::query()
            ->where('type', 'decrease')
            ->where('payment_method', 'cash')
            ->where('user_id', $shift->user_id)
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount');

        $settlements = \App\Models\TradeAdjustmentSettlement::query()
            ->join('trade_adjustments', 'trade_adjustments.id', '=', 'trade_adjustment_settlements.trade_adjustment_id')
            ->where('trade_adjustment_settlements.method', 'cash')
            ->where('trade_adjustment_settlements.user_id', $shift->user_id)
            ->whereBetween('trade_adjustment_settlements.created_at', [$from, $to])
            ->selectRaw('trade_adjustment_settlements.amount as amount, trade_adjustments.revenue_delta as delta, trade_adjustments.kind as kind')
            ->get();
        $tradeCash = 0.0;
        foreach ($settlements as $row) {
            // Hồ sơ làm giảm doanh thu (hoàn tiền khách) -> chi tiền ra; ngược lại khách trả thêm -> thu vào.
            // Trả nợ vay hàng -> chi tiền ra; thu tiền hàng cho mượn -> thu vào.
            $out = $row->kind === 'borrow' || ($row->kind !== 'lend' && (float) $row->delta < 0);
            $tradeCash += ($out ? -1 : 1) * (float) $row->amount;
        }

        return $debtCollected + $tradeCash;
    }

    /**
     * Số nợ CÒN LẠI của các đơn bán/phiếu sửa trong ca.
     * Tiền trả nợ thu theo khách chứ không theo từng đơn, nên coi như trả cho khoản nợ cũ nhất trước:
     * dư nợ hiện tại của khách thuộc về các lần ghi nợ mới nhất.
     */
    private function customerDebtFor(WorkShift $shift): float
    {
        $mine = [];
        $customerIds = collect();
        foreach ([
            \App\Models\Sale::class => $shift->sales()->where('status', '!=', 'cancelled')->whereNotNull('customer_id'),
            \App\Models\Repair::class => $this->returnedRepairs($shift)->whereNotNull('customer_id'),
        ] as $type => $query) {
            foreach ($query->get(['id', 'customer_id']) as $record) {
                $mine[$type . ':' . $record->id] = true;
                $customerIds->push((int) $record->customer_id);
            }
        }
        if ($mine === []) {
            return 0.0;
        }

        $balances = \App\Models\Customer::withTrashed()
            ->whereIn('id', $customerIds->unique()->values())
            ->where('debt_balance', '>', 0)
            ->pluck('debt_balance', 'id');

        $total = 0.0;
        foreach ($balances as $customerId => $balance) {
            $rows = \App\Models\CustomerDebt::query()
                ->where('customer_id', $customerId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(['type', 'amount', 'source_type', 'source_id', 'note']);

            // Khoản đã hoàn tác (hủy đơn) không tính là nợ của đơn đó nữa.
            $reversed = [];
            foreach ($rows as $row) {
                if ($row->type === 'decrease' && $row->source_id && ! str_starts_with((string) $row->note, 'Trích tiền thừa')) {
                    $key = $row->source_type . ':' . $row->source_id;
                    $reversed[$key] = ($reversed[$key] ?? 0) + (float) $row->amount;
                }
            }

            $remaining = (float) $balance;
            foreach ($rows->where('type', 'increase') as $row) {
                $key = $row->source_type . ':' . $row->source_id;
                $offset = min((float) $row->amount, $reversed[$key] ?? 0);
                if ($offset > 0) {
                    $reversed[$key] -= $offset;
                }
                $take = min((float) $row->amount - $offset, $remaining);
                $remaining -= $take;
                if (isset($mine[$key])) {
                    $total += $take;
                }
                if ($remaining <= 0) {
                    break;
                }
            }
        }

        return round($total, 2);
    }
}

