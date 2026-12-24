<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\RecurringExpensePayment;
use App\Models\UtilityRate;
use App\Support\FuzzyMatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ExpenseController extends Controller
{
    /** Loại chi chọn được khi tạo mới. */
    private const CATEGORIES = ['electricity', 'water', 'rent', 'internet', 'salary', 'tax', 'other'];
    /** Loại cũ vẫn hợp lệ để các phiếu đã ghi trước đây sửa/lọc được. */
    private const LEGACY_CATEGORIES = ['utilities', 'supplies'];
    private const METER_CATEGORIES = ['electricity', 'water'];

    private static function allCategories(): array
    {
        return array_merge(self::CATEGORIES, self::LEGACY_CATEGORIES);
    }

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'category' => ['nullable', 'in:' . implode(',', self::allCategories())],
            'status' => ['nullable', 'in:paid,pending'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $month = $filters['month'] ?? now()->format('Y-m');
        $monthStart = $month . '-01';
        $monthEnd = now()->parse($monthStart)->endOfMonth()->toDateString();
        $perPage = in_array((int) $request->query('per_page', 10), [10, 20, 50, 100], true)
            ? (int) $request->query('per_page', 10) : 10;
        $sortBy = in_array($request->query('sort_by'), ['expense_date', 'category', 'description', 'recipient', 'amount', 'status'], true)
            ? $request->query('sort_by') : 'expense_date';
        $sortOrder = $request->query('sort_order') === 'asc' ? 'asc' : 'desc';
        $inMonth = fn () => Expense::query()->whereBetween('expense_date', [$monthStart, $monthEnd]);

        $expenses = $inMonth()
            ->with('user:id,name')
            ->when($filters['category'] ?? null, fn ($q, $category) => $q->where('category', $category))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(function ($match) use ($search): void {
                FuzzyMatcher::applyTokens($match, $search, ['description', 'recipient']);
            }))
            ->orderBy($sortBy, $sortOrder)->orderByDesc('id')->paginate($perPage)->withQueryString();

        $schedules = RecurringExpense::query()->with(['payments' => fn ($query) => $query->where('period', $month)])
            ->orderBy('due_day')->orderBy('description')->get()
            ->each(function (RecurringExpense $schedule) use ($month): void {
                $schedule->setAttribute('is_due_in_period', $schedule->isDueInPeriod($month));
                $schedule->setAttribute('due_months', $schedule->dueMonths());
                $schedule->setAttribute('next_due_period', $schedule->nextDuePeriod($month));
            });

        // Lịch còn phải trả trong tháng đang xem (đang bật, đến hạn kỳ này, chưa ghi nhận thanh toán).
        $unpaid = $schedules->filter(fn (RecurringExpense $r) => $r->is_active && $r->is_due_in_period && $r->payments->isEmpty());
        $pendingExpenses = $inMonth()->where('status', 'pending');

        return Inertia::render('Expenses/Index', [
            'expenses' => $expenses,
            'filters' => ['month' => $month, 'category' => $filters['category'] ?? '', 'status' => $filters['status'] ?? '', 'search' => $filters['search'] ?? '', 'sort_by' => $sortBy, 'sort_order' => $sortOrder, 'per_page' => $perPage],
            'summary' => [
                'total' => (float) $inMonth()->where('status', 'paid')->sum('amount'),
                'count' => (int) $inMonth()->count(),
                'pending_amount' => (float) (clone $pendingExpenses)->sum('amount') + (float) $unpaid->where('calc_type', 'fixed')->sum('amount'),
                'pending_items' => (clone $pendingExpenses)->count() + $unpaid->count(),
                'pending_meter_items' => $unpaid->where('calc_type', 'meter')->count(),
            ],
            'categories' => self::CATEGORIES,
            'legacyCategories' => Expense::query()->whereIn('category', self::LEGACY_CATEGORIES)->distinct()->pluck('category')->values(),
            'utilityRates' => UtilityRate::allForForm(),
            'canManage' => $request->user()->can('expenses.manage'),
            'recurringExpenses' => $schedules,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, true);
        $saveRate = (bool) $request->boolean('save_rate', true);

        // Mặc định thanh toán ngay (tiền mặt nếu không chọn); bỏ tick thì để "chờ thanh toán".
        $payNow = $request->boolean('pay_now');
        $data = array_merge($data, $payNow
            ? ['status' => 'paid', 'paid_amount' => $data['amount'], 'payment_method' => $data['payment_method'] ?? 'cash', 'user_id' => $request->user()->id]
            : ['status' => 'pending', 'paid_amount' => null, 'payment_method' => null, 'user_id' => $request->user()->id]);

        DB::transaction(function () use ($data, $saveRate): void {
            Expense::create($data);
            if (! empty($data['meter_new_index']) && $data['meter_new_index'] > ($data['meter_old_index'] ?? 0)) {
                $this->syncUtilityRate($data['category'], (int) $data['meter_new_index'], (float) ($data['unit_price'] ?? 0), $saveRate);
            }
        });

        return back()->with('success', $payNow ? 'Đã tạo phiếu chi và thanh toán.' : 'Đã tạo phiếu chi (chờ thanh toán).');
    }

    public function update(Request $request, Expense $expense): RedirectResponse
    {
        $data = $this->validated($request, false);
        // Chỉ phiếu đã thanh toán mới có hình thức thanh toán.
        $data['payment_method'] = $expense->status === 'paid' ? ($data['payment_method'] ?? $expense->payment_method) : null;
        $expense->update($data);
        return back()->with('success', 'Đã cập nhật khoản chi.');
    }

    public function pay(Request $request, Expense $expense): RedirectResponse
    {
        if ($expense->status === 'paid') {
            return back()->withErrors(['payment_method' => 'Khoản chi này đã được thanh toán.']);
        }

        $data = $request->validate([
            'payment_method' => ['required', 'in:cash,bank,card'],
            'paid_amount' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'paid_date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $expense->update([
            'status' => 'paid',
            'payment_method' => $data['payment_method'],
            'paid_amount' => $data['paid_amount'],
            'expense_date' => $data['paid_date'],
            'note' => filled($data['note'] ?? null) ? $data['note'] : $expense->note,
        ]);

        return back()->with('success', 'Đã thanh toán khoản chi.');
    }

    public function destroy(Expense $expense): RedirectResponse
    {
        $expense->delete();
        return back()->with('success', 'Đã xóa khoản chi.');
    }

    public function storeRecurring(Request $request): RedirectResponse
    {
        $data = $this->validatedRecurring($request);
        $data['user_id'] = $request->user()->id;
        RecurringExpense::create($data);
        $this->syncScheduleRate($data);
        return back()->with('success', 'Đã tạo lịch nhắc chi phí cố định.');
    }

    public function updateRecurring(Request $request, RecurringExpense $recurringExpense): RedirectResponse
    {
        $data = $this->validatedRecurring($request);
        $recurringExpense->update($data);
        $this->syncScheduleRate($data);
        return back()->with('success', 'Đã cập nhật lịch chi phí cố định.');
    }

    public function destroyRecurring(RecurringExpense $recurringExpense): RedirectResponse
    {
        $recurringExpense->delete();
        return back()->with('success', 'Đã xóa lịch chi phí cố định.');
    }

    public function markRecurringPaid(Request $request, RecurringExpense $recurringExpense): RedirectResponse
    {
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'paid_date' => ['required', 'date'],
            'payment_method' => ['required', 'in:cash,bank,card'],
            'paid_amount' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'new_index' => ['nullable', 'integer', 'min:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'save_rate' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! $recurringExpense->isDueInPeriod($data['period'])) {
            return back()->withErrors(['period' => 'Tháng này không nằm trong chu kỳ đóng của khoản chi này.']);
        }
        if ($recurringExpense->payments()->where('period', $data['period'])->exists()) {
            return back()->withErrors(['period' => 'Kỳ này đã được ghi nhận thanh toán.']);
        }

        $amount = (float) $recurringExpense->amount;
        $meter = ['meter_old_index' => null, 'meter_new_index' => null, 'unit_price' => null];

        if ($recurringExpense->calc_type === 'meter') {
            $old = (int) $recurringExpense->last_index;
            $new = (int) ($data['new_index'] ?? 0);
            $price = (float) ($data['unit_price'] ?? $recurringExpense->unit_price);
            if ($new <= $old) {
                return back()->withErrors(['new_index' => "Chỉ số mới phải lớn hơn chỉ số cũ ({$old})."]);
            }
            if ($price <= 0) {
                return back()->withErrors(['unit_price' => 'Vui lòng nhập đơn giá.']);
            }
            $amount = ($new - $old) * $price;
            $meter = ['meter_old_index' => $old, 'meter_new_index' => $new, 'unit_price' => $price];
        }

        DB::transaction(function () use ($request, $recurringExpense, $data, $amount, $meter): void {
            $expense = Expense::create([
                'category' => $recurringExpense->category,
                'description' => $recurringExpense->description . ' (Kỳ T' . (int) substr($data['period'], 5) . '/' . substr($data['period'], 0, 4) . ')',
                'amount' => $amount,
                'paid_amount' => $data['paid_amount'],
                'expense_date' => $data['paid_date'],
                'payment_method' => $data['payment_method'],
                'status' => 'paid',
                'recipient' => $recurringExpense->recipient,
                'note' => filled($data['note'] ?? null) ? $data['note'] : $recurringExpense->note,
                'user_id' => $request->user()->id,
            ] + $meter);
            RecurringExpensePayment::create([
                'recurring_expense_id' => $recurringExpense->id,
                'period' => $data['period'],
                'paid_date' => $data['paid_date'],
                'amount' => $amount,
                'expense_id' => $expense->id,
                'user_id' => $request->user()->id,
            ]);

            // Chỉ số mới + đơn giá trở thành đầu kỳ sau.
            if ($meter['meter_new_index'] !== null && $request->boolean('save_rate', true)) {
                $recurringExpense->update(['last_index' => $meter['meter_new_index'], 'unit_price' => $meter['unit_price']]);
                $this->syncUtilityRate($recurringExpense->category, $meter['meter_new_index'], (float) $meter['unit_price'], true);
            }
        });

        return back()->with('success', 'Đã ghi nhận thanh toán và thêm vào sổ chi phí.');
    }

    public static function dashboardReminders(): array
    {
        if (! auth()->user()?->can('expenses.view')) return [];
        $today = now()->startOfDay();
        $rows = [];
        foreach (RecurringExpense::query()->where('is_active', true)->with('payments')->get() as $schedule) {
            foreach ([$today->copy(), $today->copy()->addMonthNoOverflow()->startOfMonth()] as $monthStart) {
                $period = $monthStart->format('Y-m');
                if (! $schedule->isDueInPeriod($period)) continue; // chu kỳ quý/năm: tháng không đến hạn thì không nhắc
                if ($schedule->payments->contains('period', $period)) continue;
                $due = $monthStart->copy()->day(min((int) $schedule->due_day, $monthStart->daysInMonth));
                $daysUntil = (int) $today->diffInDays($due, false);
                if ($daysUntil <= (int) $schedule->remind_days && ($daysUntil >= 0 || $period === $today->format('Y-m'))) {
                    $rows[] = ['id' => $schedule->id, 'description' => $schedule->description, 'category' => $schedule->category, 'amount' => (float) $schedule->amount, 'due_date' => $due->toDateString(), 'period' => $period, 'days_until' => $daysUntil];
                }
            }
        }
        usort($rows, fn ($a, $b) => $a['due_date'] <=> $b['due_date']);
        return $rows;
    }

    private function validatedRecurring(Request $request): array
    {
        $data = $request->validate([
            'category' => ['required', 'in:' . implode(',', self::allCategories())],
            'calc_type' => ['required', 'in:fixed,meter'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999', 'required_if:calc_type,fixed'],
            'last_index' => ['nullable', 'integer', 'min:0', 'required_if:calc_type,meter'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'required_if:calc_type,meter'],
            'due_day' => ['required', 'integer', 'between:1,31'],
            'interval_months' => ['required', 'integer', 'in:1,2,3,4,6,12,24,36,48'],
            'start_month' => ['nullable', 'date_format:Y-m'],
            'remind_days' => ['required', 'integer', 'between:0,30'],
            'payment_method' => ['nullable', 'in:cash,bank,card'],
            'recipient' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($data['calc_type'] === 'meter') {
            if (! in_array($data['category'], self::METER_CATEGORIES, true)) {
                throw ValidationException::withMessages(['calc_type' => 'Chỉ khoản điện, nước mới tính theo chỉ số công tơ.']);
            }
            $data['amount'] = 0;
        } else {
            if ((float) ($data['amount'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['amount' => 'Vui lòng nhập số tiền dự kiến mỗi kỳ.']);
            }
            $data['last_index'] = null;
            $data['unit_price'] = null;
        }
        $data['payment_method'] = $data['payment_method'] ?? 'cash';

        // Hàng tháng không cần tháng bắt đầu; chu kỳ dài mà chưa chọn thì tính từ tháng hiện tại.
        $data['start_month'] = (int) $data['interval_months'] === 1
            ? null
            : ($data['start_month'] ?? now()->format('Y-m'));

        return $data;
    }

    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'category' => ['required', 'in:' . implode(',', $creating ? self::CATEGORIES : self::allCategories())],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'expense_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'in:cash,bank,card'],
            'recipient' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:2000'],
            'meter_old_index' => ['nullable', 'integer', 'min:0'],
            'meter_new_index' => ['nullable', 'integer', 'min:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'save_rate' => ['sometimes', 'boolean'],
            'pay_now' => ['sometimes', 'boolean'],
        ]);
        unset($data['save_rate'], $data['pay_now']);

        // Chỉ số công tơ chỉ có ý nghĩa với điện, nước.
        if (! in_array($data['category'], self::METER_CATEGORIES, true)) {
            $data['meter_old_index'] = $data['meter_new_index'] = $data['unit_price'] = null;
        }

        return $data;
    }

    /** Lịch tính theo công tơ: chỉ số đầu kỳ và đơn giá nhập ở đây trở thành mặc định cho loại đó. */
    private function syncScheduleRate(array $data): void
    {
        if (($data['calc_type'] ?? null) !== 'meter' || ! in_array($data['category'], self::METER_CATEGORIES, true)) return;

        UtilityRate::forCategory($data['category'])->update(['last_index' => $data['last_index'], 'unit_price' => $data['unit_price']]);
    }

    /** Chỉ số mới luôn thành đầu kỳ sau; đơn giá chỉ lưu khi người dùng chọn. Lịch định kỳ cùng loại cũng được đồng bộ. */
    private function syncUtilityRate(string $category, int $newIndex, float $unitPrice, bool $saveRate): void
    {
        if (! in_array($category, self::METER_CATEGORIES, true)) return;

        $rate = UtilityRate::forCategory($category);
        $rate->last_index = $newIndex;
        if ($saveRate && $unitPrice > 0) $rate->unit_price = $unitPrice;
        $rate->save();

        RecurringExpense::query()->where('category', $category)->where('calc_type', 'meter')->get()->each(function (RecurringExpense $schedule) use ($newIndex, $unitPrice, $saveRate): void {
            $schedule->last_index = $newIndex;
            if ($saveRate && $unitPrice > 0) $schedule->unit_price = $unitPrice;
            $schedule->save();
        });
    }
}
