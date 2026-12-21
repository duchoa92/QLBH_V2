<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeAdjustmentGift extends Model
{
    protected $fillable = ['trade_adjustment_id', 'sale_item_gift_id', 'product_id', 'variant_id', 'product_imei_id', 'quantity', 'unit_cost', 'state', 'deduct_amount'];
    protected $casts = ['unit_cost' => 'decimal:2', 'deduct_amount' => 'decimal:2'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
