<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeAdjustment extends Model
{
    protected $fillable = ['code', 'kind', 'party_type', 'party_id', 'party_name', 'status', 'total_amount', 'settled_amount', 'due_date', 'note', 'user_id'];
    protected $casts = ['due_date' => 'date', 'total_amount' => 'decimal:2', 'settled_amount' => 'decimal:2'];

    public function items(): HasMany { return $this->hasMany(TradeAdjustmentItem::class); }
    public function settlements(): HasMany { return $this->hasMany(TradeAdjustmentSettlement::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
