<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Loại chi mới (electricity, water...) và phiếu "chờ thanh toán" chưa có hình thức thanh toán.
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('category', 50)->change();
            $table->string('payment_method', 20)->nullable()->change();
        });

        Schema::table('expenses', function (Blueprint $table) {
            // Các phiếu chi cũ đều đã chi thật nên mặc định là "paid".
            $table->string('status', 20)->default('paid')->after('payment_method')->index();
            $table->decimal('paid_amount', 15, 2)->nullable()->after('amount');
            $table->unsignedBigInteger('meter_old_index')->nullable();
            $table->unsignedBigInteger('meter_new_index')->nullable();
            $table->decimal('unit_price', 15, 2)->nullable();
        });
        DB::table('expenses')->update(['paid_amount' => DB::raw('amount')]);

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->string('category', 50)->change();
            $table->string('calc_type', 10)->default('fixed')->after('category'); // fixed | meter
            $table->unsignedBigInteger('last_index')->nullable();
            $table->decimal('unit_price', 15, 2)->nullable();
        });

        // Chỉ số công tơ gần nhất và đơn giá mặc định cho từng loại (điện, nước).
        Schema::create('utility_rates', function (Blueprint $table) {
            $table->id();
            $table->string('category', 50)->unique();
            $table->unsignedBigInteger('last_index')->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->timestamps();
        });
        DB::table('utility_rates')->insert([
            ['category' => 'electricity', 'last_index' => 0, 'unit_price' => 3500, 'created_at' => now(), 'updated_at' => now()],
            ['category' => 'water', 'last_index' => 0, 'unit_price' => 12000, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('utility_rates');
        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->dropColumn(['calc_type', 'last_index', 'unit_price']);
        });
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn(['status', 'paid_amount', 'meter_old_index', 'meter_new_index', 'unit_price']);
        });
    }
};
