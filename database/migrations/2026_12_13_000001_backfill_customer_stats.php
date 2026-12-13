<?php

use App\Models\Customer;
use App\Services\CustomerStatsService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Sửa số liệu cũ của toàn bộ khách hàng. */
    public function up(): void
    {
        Customer::withTrashed()->select('id')->chunkById(200, function ($customers): void {
            CustomerStatsService::sync(...$customers->pluck('id')->all());
        });
    }

    public function down(): void
    {
    }
};
