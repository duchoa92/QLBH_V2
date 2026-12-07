<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Promotion extends Model
{
    protected $guarded = [];

    protected $casts = ['config' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];

    /** Đang hiệu lực: trạng thái active và nằm trong khoảng thời gian (nếu có). */
    public function scopeRunning($query)
    {
        return $query->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }
}
