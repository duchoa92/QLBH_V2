<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RewardGift extends Model
{
    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }

    /** Quà khách đang thấy: bật, và (nếu gắn chương trình) chương trình đó đang chạy. */
    public function scopeAvailable($query)
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('promotion_id')
                ->orWhereIn('promotion_id', Promotion::query()->running()->select('id')));
    }
}
