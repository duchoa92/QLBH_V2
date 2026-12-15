<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeAdjustmentItem extends Model
{
    protected $fillable = ['trade_adjustment_id', 'product_id', 'quantity', 'unit_amount', 'line_amount', 'serial_number'];
    protected $casts = ['unit_amount' => 'decimal:2', 'line_amount' => 'decimal:2'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
