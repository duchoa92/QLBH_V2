<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalRegistration extends Model
{
    protected $guarded = [];

    protected $hidden = ['pin_hash', 'descriptors'];

    protected $casts = [
        'birthday' => 'date',
        'descriptors' => 'array',
        'photo_paths' => 'array',
        'consented_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];
}
