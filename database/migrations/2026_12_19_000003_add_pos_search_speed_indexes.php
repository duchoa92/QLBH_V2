<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Chỉ mục ghép cho các truy vấn phụ của tìm kiếm POS (giá IMEI trong kho, cờ VAT theo sản phẩm). */
    private array $indexes = [
        ['product_imeis', ['product_id', 'status'], 'product_imeis_product_status_index'],
        ['stock_import_items', ['product_id', 'has_vat', 'is_used'], 'stock_import_items_product_vat_index'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$table, $columns, $name]) {
            if (! Schema::hasTable($table) || Schema::hasIndex($table, $name)) {
                continue;
            }
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as [$table, , $name]) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }
};
