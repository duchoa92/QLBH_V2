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
        'total_amount', 'settled_amount', 'due_date', 'note', 'reason', 'resolution_note', 'closed_at', 'user_id',
    ];
    protected $casts = [
        'due_date' => 'date', 'closed_at' => 'datetime', 'warranty_expires_at' => 'datetime',
        'total_amount' => 'decimal:2', 'settled_amount' => 'decimal:2',
    ];

    public function items(): HasMany { return $this->hasMany(TradeAdjustmentItem::class); }
    public function settlements(): HasMany { return $this->hasMany(TradeAdjustmentSettlement::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class); }
    public function repair(): BelongsTo { return $this->belongsTo(Repair::class); }
    public function linkedAdjustment(): BelongsTo { return $this->belongsTo(self::class, 'linked_adjustment_id'); }
}
