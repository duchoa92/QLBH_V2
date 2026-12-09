<?php

use App\Models\Product;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Mã / dòng máy tương thích (vd. kính cường lực dán chung nhiều máy): chỉ dùng để tìm kiếm.
            $table->text('search_keywords')->nullable()->after('model');
        });

        // search_text gồm cả mô tả + mã tương thích nên 255 ký tự không đủ.
        Schema::table('products', function (Blueprint $table) {
            $table->text('search_text')->nullable()->change();
        });

        // Dựng lại search_text cho sản phẩm đã có để tìm được cả nội dung mô tả.
        Product::withTrashed()->with(['category', 'brand'])->chunkById(200, function ($products) {
            foreach ($products as $product) {
                $product->timestamps = false;
                $product->save(); // sự kiện saving tự dựng lại search_text
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('search_keywords');
        });
    }
};
