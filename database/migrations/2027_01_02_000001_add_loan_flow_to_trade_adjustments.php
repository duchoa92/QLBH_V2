<?php

use App\Services\Stock\StockBatchAllocator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Vay / mượn hàng: ghi lại lô, IMEI và giá vốn của hàng vào - ra kho để trả và đối chiếu được. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trade_adjustment_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('trade_adjustment_items', 'stock_batch_id')) {
                $table->unsignedBigInteger('stock_batch_id')->nullable();
            }
            if (! Schema::hasColumn('trade_adjustment_items', 'batches')) {
                $table->json('batches')->nullable();
            }
        });

        Schema::table('trade_adjustment_settlements', function (Blueprint $table): void {
            foreach (['variant_id', 'product_imei_id', 'stock_batch_id'] as $column) {
                if (! Schema::hasColumn('trade_adjustment_settlements', $column)) {
                    $table->unsignedBigInteger($column)->nullable();
                }
            }
            if (! Schema::hasColumn('trade_adjustment_settlements', 'goods_cost')) {
                $table->decimal('goods_cost', 18, 2)->nullable();
            }
            if (! Schema::hasColumn('trade_adjustment_settlements', 'batches')) {
                $table->json('batches')->nullable();
            }
        });

        // Phiếu mượn cũ chỉ cộng cột tồn, chưa có lô: tạo lô cho phần thiếu để bán được ở POS.
        $productIds = DB::table('trade_adjustment_items as i')
            ->join('trade_adjustments as t', 't.id', '=', 'i.trade_adjustment_id')
            ->where('t.kind', 'borrow')->distinct()->pluck('i.product_id');
        foreach ($productIds as $productId) {
            DB::transaction(fn () => app(StockBatchAllocator::class)->ensureCoverage((int) $productId, null));
        }
    }

    public function down(): void
    {
        Schema::table('trade_adjustment_settlements', fn (Blueprint $table) => $table->dropColumn(['variant_id', 'product_imei_id', 'stock_batch_id', 'goods_cost', 'batches']));
        Schema::table('trade_adjustment_items', fn (Blueprint $table) => $table->dropColumn(['stock_batch_id', 'batches']));
    }
};
