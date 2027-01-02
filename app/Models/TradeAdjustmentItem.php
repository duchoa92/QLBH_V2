<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeAdjustmentItem extends Model
{
    protected $fillable = ['trade_adjustment_id', 'product_id', 'variant_id', 'return_condition', 'unit_cost', 'product_imei_id', 'sale_item_id', 'quantity', 'unit_amount', 'line_amount', 'serial_number', 'imei_status_before', 'replacement_product_id', 'replacement_imei_id', 'replacement_quantity', 'replacement_serial', 'stock_batch_id', 'batches'];
    protected $casts = ['unit_amount' => 'decimal:2', 'line_amount' => 'decimal:2'];
    public function adjustment(): BelongsTo { return $this->belongsTo(TradeAdjustment::class, 'trade_adjustment_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'variant_id'); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id')->withTrashed(); }
    public function replacementProduct(): BelongsTo { return $this->belongsTo(Product::class, 'replacement_product_id'); }
    public function replacementImei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'replacement_imei_id')->withTrashed(); }
    public function saleItem(): BelongsTo { return $this->belongsTo(SaleItem::class); }
}
