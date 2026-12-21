<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('repair_parts', 'imei_id')) {
            Schema::table('repair_parts', function (Blueprint $table): void {
                // Linh kiện quản lý theo IMEI/serial: ghi lại đúng chiếc đã xuất để hoàn kho khi hủy/xóa phiếu.
                $table->unsignedBigInteger('imei_id')->nullable()->after('variant_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('repair_parts', 'imei_id')) {
            Schema::table('repair_parts', fn (Blueprint $table) => $table->dropColumn('imei_id'));
        }
    }
};
