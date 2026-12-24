<?php

use App\Models\Product;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Dựng lại search_text cho sản phẩm cũ: không còn tìm theo mô tả. */
    public function up(): void
    {
        Product::withTrashed()->with(['category', 'brand'])->chunkById(200, function ($products): void {
            foreach ($products as $product) {
                $product->timestamps = false;
                $product->save(); // sự kiện saving tự dựng lại search_text
            }
        });
    }

    public function down(): void
    {
    }
};
