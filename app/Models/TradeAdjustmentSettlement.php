<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeAdjustmentSettlement extends Model
{
    protected $fillable = ['trade_adjustment_id', 'method', 'amount', 'product_id', 'quantity', 'note', 'user_id'];
    protected $casts = ['amount' => 'decimal:2'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
