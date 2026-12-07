<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalDevice extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['info' => 'array', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
}
