<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeAdjustment extends Model
{
    protected $fillable = [
        'code', 'kind', 'party_type', 'party_id', 'party_name', 'sale_id', 'repair_id', 'linked_adjustment_id',
        'status', 'stage', 'resolution', 'warranty_state', 'warranty_expires_at',
        'total_amount', 'settled_amount', 'direction', 'returned_amount', 'exchange_amount', 'fee_amount', 'fee_reason', 'gift_deduction', 'revenue_delta', 'cost_delta', 'report_date', 'due_date', 'note', 'reason', 'resolution_note', 'closed_at', 'user_id',
    ];
    protected $casts = [
        'due_date' => 'date', 'closed_at' => 'datetime', 'warranty_expires_at' => 'datetime', 'report_date' => 'date',
        'total_amount' => 'decimal:2', 'settled_amount' => 'decimal:2',
    ];

    /** Phiếu trả / đổi thay đổi thì tính lại tổng chi tiêu của khách. */
    protected static function booted(): void
    {
        $sync = function (TradeAdjustment $doc): void {
            $customerId = $doc->sale_id
                ? Sale::query()->whereKey($doc->sale_id)->value('customer_id')
                : ($doc->party_type === 'customer' ? $doc->party_id : null);
            \App\Services\CustomerStatsService::sync($customerId);
        };
        static::saved($sync);
        static::deleted($sync);
    }

    public function items(): HasMany { return $this->hasMany(TradeAdjustmentItem::class); }
    public function gifts(): HasMany { return $this->hasMany(TradeAdjustmentGift::class); }
    public function replacements(): HasMany { return $this->hasMany(TradeAdjustmentReplacement::class); }
    public function settlements(): HasMany { return $this->hasMany(TradeAdjustmentSettlement::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class); }
    public function repair(): BelongsTo { return $this->belongsTo(Repair::class); }
    public function linkedAdjustment(): BelongsTo { return $this->belongsTo(self::class, 'linked_adjustment_id'); }
}
