<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeAdjustmentSettlement extends Model
{
    protected $fillable = ['trade_adjustment_id', 'method', 'amount', 'product_id', 'quantity', 'note', 'user_id', 'variant_id', 'product_imei_id', 'stock_batch_id', 'goods_cost', 'batches'];
    protected $casts = ['amount' => 'decimal:2'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'variant_id'); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id')->withTrashed(); }
}
