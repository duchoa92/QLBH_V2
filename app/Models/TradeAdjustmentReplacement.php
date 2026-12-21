<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeAdjustmentReplacement extends Model
{
    protected $fillable = ['trade_adjustment_id', 'product_id', 'variant_id', 'product_imei_id', 'quantity', 'unit_price', 'unit_cost', 'serial'];
    protected $casts = ['unit_price' => 'decimal:2', 'unit_cost' => 'decimal:2'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
