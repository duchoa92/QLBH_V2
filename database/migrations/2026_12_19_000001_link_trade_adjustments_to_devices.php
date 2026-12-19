<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nối phiếu bảo hành / đổi trả với thiết bị (IMEI), hóa đơn bán và phiếu sửa chữa,
 * đồng thời thêm vòng đời xử lý (stage) + hướng xử lý (resolution).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('trade_adjustments', function (Blueprint $table): void {
            $table->unsignedBigInteger('sale_id')->nullable()->after('party_name')->index();
            $table->unsignedBigInteger('repair_id')->nullable()->after('sale_id')->index();
            $table->unsignedBigInteger('linked_adjustment_id')->nullable()->after('repair_id')->index();
            $table->string('stage', 20)->default('received')->after('status')->index();
            $table->string('resolution', 24)->nullable()->after('stage');
            $table->string('warranty_state', 20)->nullable()->after('resolution');
            $table->timestamp('warranty_expires_at')->nullable()->after('warranty_state');
            $table->text('reason')->nullable()->after('note');
            $table->text('resolution_note')->nullable()->after('reason');
            $table->timestamp('closed_at')->nullable()->after('resolution_note');
        });

        Schema::table('trade_adjustment_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('product_imei_id')->nullable()->after('product_id')->index();
            $table->unsignedBigInteger('sale_item_id')->nullable()->after('product_imei_id')->index();
            $table->string('imei_status_before', 24)->nullable()->after('serial_number');
        });

        // product_imeis.status trước đây là enum('in_stock','sold'); luồng bảo hành NCC cần thêm
        // 'at_supplier' (đang ở nhà cung cấp) và 'supplier_returned' (đã trả nhà cung cấp) → đổi sang chuỗi.
        Schema::table('product_imeis', function (Blueprint $table): void {
            $table->string('status', 24)->default('in_stock')->change();
        });

        // Phiếu cũ (trước khi có vòng đời): đã quyết toán thì coi như hoàn tất.
        \DB::table('trade_adjustments')->where('status', 'settled')->update(['stage' => 'completed', 'closed_at' => \DB::raw('updated_at')]);
    }

    public function down(): void
    {
        // Không đổi lại kiểu cột status của product_imeis: các IMEI có thể đang ở trạng thái mới (at_supplier...).
        Schema::table('trade_adjustment_items', function (Blueprint $table): void {
            $table->dropColumn(['product_imei_id', 'sale_item_id', 'imei_status_before']);
        });

        Schema::table('trade_adjustments', function (Blueprint $table): void {
            $table->dropColumn(['sale_id', 'repair_id', 'linked_adjustment_id', 'stage', 'resolution', 'warranty_state', 'warranty_expires_at', 'reason', 'resolution_note', 'closed_at']);
        });
    }
};
