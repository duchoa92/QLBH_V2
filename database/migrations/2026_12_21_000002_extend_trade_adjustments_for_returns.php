<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trả / đổi hàng khách: phí trừ, quà tặng kèm, hàng đổi, chênh lệch tiền và số liệu để trừ vào báo cáo theo ngày trả.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trade_adjustments', function (Blueprint $table): void {
            // pay_party: cửa hàng trả tiền cho đối tác (hoàn khách); receive_party: đối tác trả thêm (khách bù tiền).
            $table->string('direction', 16)->default('pay_party')->after('status');
            $table->decimal('returned_amount', 18, 2)->default(0)->after('total_amount');
            $table->decimal('exchange_amount', 18, 2)->default(0)->after('returned_amount');
            $table->decimal('fee_amount', 18, 2)->default(0)->after('exchange_amount');
            $table->string('fee_reason', 255)->nullable()->after('fee_amount');
            $table->decimal('gift_deduction', 18, 2)->default(0)->after('fee_reason');
            // Ảnh hưởng tới báo cáo, ghi nhận vào ngày report_date (ngày hoàn tất).
            $table->decimal('revenue_delta', 18, 2)->default(0)->after('gift_deduction');
            $table->decimal('cost_delta', 18, 2)->default(0)->after('revenue_delta');
            $table->date('report_date')->nullable()->after('cost_delta')->index();
        });

        Schema::table('trade_adjustment_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('variant_id')->nullable()->after('product_id');
            $table->string('return_condition', 16)->nullable()->after('imei_status_before'); // good | defective
            $table->decimal('unit_cost', 18, 2)->nullable()->after('return_condition');
        });

        Schema::create('trade_adjustment_gifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trade_adjustment_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sale_item_gift_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('product_imei_id')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_cost', 18, 2)->nullable();
            $table->string('state', 16); // returned (trả lại, nhập kho) | damaged (hỏng / mất, tính giá bán)
            $table->decimal('deduct_amount', 18, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('trade_adjustment_replacements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trade_adjustment_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('product_imei_id')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 18, 2)->default(0);
            $table->decimal('unit_cost', 18, 2)->default(0);
            $table->string('serial', 100)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_adjustment_replacements');
        Schema::dropIfExists('trade_adjustment_gifts');
        Schema::table('trade_adjustment_items', fn (Blueprint $table) => $table->dropColumn(['variant_id', 'return_condition', 'unit_cost']));
        Schema::table('trade_adjustments', fn (Blueprint $table) => $table->dropColumn(['direction', 'returned_amount', 'exchange_amount', 'fee_amount', 'fee_reason', 'gift_deduction', 'revenue_delta', 'cost_delta', 'report_date']));
    }
};
