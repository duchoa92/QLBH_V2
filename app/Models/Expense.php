<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    protected $fillable = ['category', 'description', 'amount', 'paid_amount', 'expense_date', 'payment_method', 'status', 'recipient', 'note', 'user_id', 'meter_old_index', 'meter_new_index', 'unit_price'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_amount' => 'decimal:2', 'unit_price' => 'decimal:2', 'expense_date' => 'date'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
