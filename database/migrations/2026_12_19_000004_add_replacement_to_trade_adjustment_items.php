<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ghi lại sản phẩm / IMEI giao đổi cho khách (hoặc nhận đổi từ NCC) trên từng dòng hồ sơ bảo hành. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('trade_adjustment_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('replacement_product_id')->nullable()->after('imei_status_before');
            $table->unsignedBigInteger('replacement_imei_id')->nullable()->after('replacement_product_id')->index();
            $table->unsignedInteger('replacement_quantity')->nullable()->after('replacement_imei_id');
            $table->string('replacement_serial', 100)->nullable()->after('replacement_quantity');
        });
    }

    public function down(): void
    {
        Schema::table('trade_adjustment_items', function (Blueprint $table): void {
            $table->dropColumn(['replacement_product_id', 'replacement_imei_id', 'replacement_quantity', 'replacement_serial']);
        });
    }
};
