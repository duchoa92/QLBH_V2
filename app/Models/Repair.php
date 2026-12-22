<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Customer;

class Repair extends Model
{
    use SoftDeletes;

    /** Doanh thu sửa chữa nằm trong tổng chi tiêu của khách nên phải tính lại khi phiếu thay đổi. */
    protected static function booted(): void
    {
        $sync = fn (Repair $repair) => \App\Services\CustomerStatsService::sync(
            $repair->customer_id,
            $repair->getOriginal('customer_id'),
        );
        // Điểm thưởng của phiếu sửa phụ thuộc cài đặt "Tích điểm cho đơn sửa"; lỗi tích điểm không được làm hỏng việc lưu phiếu.
        $points = function (Repair $repair): void {
            try {
                \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\CustomerPointService::class)->syncRepair($repair));
            } catch (\Throwable $e) {
                report($e);
            }
        };
        static::saved($sync);
        static::saved($points);
        static::deleted($sync);
        static::deleted($points);
        static::restored($sync);
        static::restored($points);
    }

    /** @var array<int, string> */
    protected $hidden = [
        'screen_password',
        'screen_pattern',
        'account_type',
        'account_email',
        'account_password',
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [

        'code',
        'customer_id',

        'customer_name',
        'customer_phone',
        'contact_phone',

        'device_name',
        'model',
        'imei',
        'serial',

        'screen_password',
        'screen_pattern',
        'screen_lock_type',

        'account_type',
        'account_email',
        'account_password',

        'issue',
        'repair_request',
        'accessories',

        'estimated_cost',
        'parts_total',
        'labor_cost',
        'surcharge',
        'final_cost',
        'discount_amount',
        'paid_amount',
        'change_amount',
        'payment_method',
        'cash_received_amount',
        'bank_received_amount',
        'bank_account',
        'payment_note',

        'status',

        'intake_type',
        'warranty_source_type',
        'warranty_source_id',
        'warranty_expires_at',
        'warranty_status',
        'warranty_declined_at',
        'warranty_decline_reason',
        'warranty_covered_amount',

        'repair_warranty_days',
        'repair_warranty_started_at',
        'repair_warranty_expires_at',
        'repair_warranty_voided_at',
        'repair_warranty_void_reason',
        'repair_warranty_voided_by',

        'note',

        'technician_id',

        'received_at',
        'completed_at',
        'returned_at',
        'work_shift_id',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [

        'issue' => 'array',
        'screen_password' => 'encrypted',
        'screen_pattern' => 'encrypted',
        'account_password' => 'encrypted',

        'accessories' => 'array',

        'received_at' => 'datetime',

        'completed_at' => 'datetime',

        'returned_at' => 'datetime',
        'warranty_expires_at' => 'datetime',
        'warranty_declined_at' => 'datetime',
        'repair_warranty_started_at' => 'datetime',
        'repair_warranty_expires_at' => 'datetime',
        'repair_warranty_voided_at' => 'datetime',
    ];

    /**
     * Ảnh sửa chữa
     */
    public function images(): HasMany
    {
        return $this->hasMany(
            RepairImage::class
        );
    }

    /**
     * Kỹ thuật viên
     */
    public function technician(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'technician_id'
        );
    }

    /**
     * Lịch sử sửa chữa
     */
    public function timelines(): HasMany
    {
        return $this->hasMany(
            RepairTimeline::class
        )->latest('created_at')->latest('id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(RepairPart::class);
    }

        /**
     * Khách hàng.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(
            Customer::class
        );
    }
    
}
