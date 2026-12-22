<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Thu tiền trả máy sửa theo kiểu kết hợp (tiền mặt + chuyển khoản): lưu từng phần để báo cáo/ca tính đúng. */
    public function up(): void
    {
        Schema::table('repairs', function (Blueprint $table) {
            if (! Schema::hasColumn('repairs', 'cash_received_amount')) {
                $table->decimal('cash_received_amount', 15, 2)->default(0)->after('payment_method');
            }
            if (! Schema::hasColumn('repairs', 'bank_received_amount')) {
                $table->decimal('bank_received_amount', 15, 2)->default(0)->after('cash_received_amount');
            }
            if (! Schema::hasColumn('repairs', 'bank_account')) {
                $table->string('bank_account', 50)->nullable()->after('bank_received_amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('repairs', function (Blueprint $table) {
            foreach (['bank_account', 'bank_received_amount', 'cash_received_amount'] as $column) {
                if (Schema::hasColumn('repairs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
