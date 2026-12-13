<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Một lần sửa / hủy bớt / hủy hóa đơn: ai làm, vì sao, thay đổi gì, công nợ trước và sau. */
class SaleHistory extends Model
{
    public const ACTIONS = [
        'edit' => 'Sửa đơn hàng',
        'cancel_items' => 'Hủy bớt sản phẩm',
        'cancel' => 'Hủy hóa đơn',
    ];

    protected $fillable = [
        'sale_id', 'customer_id', 'action', 'reason', 'changes',
        'old_total', 'new_total', 'old_debt', 'new_debt', 'user_id',
    ];

    protected $casts = [
        'changes' => 'array',
        'old_total' => 'float',
        'new_total' => 'float',
        'old_debt' => 'float',
        'new_debt' => 'float',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
