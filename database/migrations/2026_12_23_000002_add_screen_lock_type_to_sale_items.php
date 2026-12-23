<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Kiểu khóa màn hình (pin / password / pattern) và mẫu hình (mã hóa) của máy khách để lại khi bán. */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_items', 'device_screen_lock_type')) {
                $table->string('device_screen_lock_type', 20)->nullable();
            }
            if (! Schema::hasColumn('sale_items', 'device_screen_pattern')) {
                $table->text('device_screen_pattern')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            foreach (['device_screen_pattern', 'device_screen_lock_type'] as $column) {
                if (Schema::hasColumn('sale_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
