<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Thông tin đăng nhập máy khách để lại khi bán (mật khẩu máy, tài khoản, mật khẩu tài khoản) — lưu mã hóa. */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            foreach (['device_screen_password', 'device_account_email', 'device_account_password'] as $column) {
                if (! Schema::hasColumn('sale_items', $column)) {
                    $table->text($column)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            foreach (['device_account_password', 'device_account_email', 'device_screen_password'] as $column) {
                if (Schema::hasColumn('sale_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
