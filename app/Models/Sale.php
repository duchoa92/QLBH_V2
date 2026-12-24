<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use App\Models\SaleItem;

class Sale extends Model
{
    /** Luôn kèm danh sách sản phẩm đã hủy riêng lẻ để modal chi tiết hiển thị được. */
    protected $with = ['cancelledItems'];

    protected $fillable = [

        'code',
        'customer_id',
        'user_id',
        'work_shift_id',
        'subtotal',
        'discount',
        'invoice_discount',
        'tax',
        'extra_fee',
        'grand_total',
        'paid_amount',
        'cash_received_amount',
        'bank_received_amount',
        'change_amount',
        'payment_method',
        'bank_account',
        'status',
        'cancel_reason', 
        'cancelled_at',
        'note',

    ];

    /** Mọi thay đổi hóa đơn (bán, sửa, đổi khách, hủy) đều tính lại số liệu khách hàng. */
    protected static function booted(): void
    {
        $sync = fn (Sale $sale) => \App\Services\CustomerStatsService::sync(
            $sale->customer_id,
            $sale->getOriginal('customer_id'),
        );
        static::saved($sync);
        static::deleted($sync);
    }

    public function items(): HasMany
    {
        return $this->hasMany(
            SaleItem::class
        );
    }

    public function cancelledItems(): MorphMany
    {
        return $this->morphMany(OrderItemCancellation::class, 'order')->orderBy('id');
    }

    public function customerDebtEntries(): MorphMany
    {
        return $this->morphMany(CustomerDebt::class, 'source');
    }

    /**
     * Tiền hàng trả đã gạch vào công nợ của hóa đơn (trừ đi phần đổi hàng ghi nợ thêm).
     * Phiếu trả / đổi ghi sổ công nợ theo chính phiếu đó, nên phải nối qua trade_adjustments.sale_id.
     */
    public const RETURN_CREDIT_SQL = '(SELECT COALESCE(SUM(CASE WHEN cd.type = ? THEN cd.amount ELSE -cd.amount END), 0) FROM customer_debts cd INNER JOIN trade_adjustments ta ON ta.id = cd.source_id WHERE cd.source_type = ? AND ta.sale_id = sales.id)';

    /** @return array<int, string> */
    public static function returnCreditBindings(): array
    {
        return ['decrease', TradeAdjustment::class];
    }

    /** Thêm cột `return_credit` vào truy vấn danh sách hóa đơn. */
    public function scopeWithReturnCredit(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('sales.*');
        }

        return $query->selectRaw(self::RETURN_CREDIT_SQL . ' as return_credit', self::returnCreditBindings());
    }

    public function returnCredit(): float
    {
        if (array_key_exists('return_credit', $this->attributes)) {
            return (float) $this->attributes['return_credit'];
        }

        return (float) (self::query()->whereKey($this->getKey())->withReturnCredit()->toBase()->first()?->return_credit ?? 0);
    }

    /** Còn nợ thật của hóa đơn: tổng - đã trả - tiền hàng trả đã gạch nợ. */
    public function dueAmount(): float
    {
        return round(max(0, (float) $this->grand_total - (float) $this->paid_amount - $this->returnCredit()), 2);
    }

    /**
     * Gắn `old_debt_paid`: số tiền thừa của hóa đơn này đã dùng để trả nợ cũ.
     * Dùng chung cho trang Hóa đơn, phiếu in và API (trước đây lặp ở 3 nơi).
     */
    public function withOldDebtPaid(): static
    {
        $this->setAttribute('return_credit', $this->returnCredit());

        return $this->setAttribute('old_debt_paid', (float) $this->customerDebtEntries()
            ->where('type', 'decrease')
            ->where('note', 'like', 'Trích tiền thừa hóa đơn%')
            ->sum('amount'));
    }

    // Khách hàng
    public function customer()
    {
        return $this->belongsTo(
            Customer::class
        );
    }

    // Người dùng
    public function user()
    {
        return $this->belongsTo(
            User::class
        );
    }

}
